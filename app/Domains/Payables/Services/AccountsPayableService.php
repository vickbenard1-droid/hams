<?php

declare(strict_types=1);

namespace App\Domains\Payables\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\SequenceGeneratorService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccountsPayableService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
        private readonly SequenceGeneratorService $sequenceGenerator,
    ) {}

    /**
     * Posts a Supplier Bill: Dr Expense + Dr Input VAT | Cr WHT Payable + Cr Accounts Payable.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createAndPostBill(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $payload): object {
            $supplier = DB::table('suppliers')
                ->where('organisation_id', $orgId)
                ->where('id', $payload['supplier_id'])
                ->firstOrFail();

            $currency = strtoupper($payload['currency_code'] ?? $supplier->currency_code);
            $rate = (string) ($payload['exchange_rate'] ?? '1.00000000');
            $billDate = $payload['bill_date'];
            $subtotal = DecimalMath::round4($payload['subtotal']);
            $taxTotal = DecimalMath::round4($payload['tax_total'] ?? '0');
            $whtTotal = DecimalMath::round4($payload['wht_total'] ?? '0');
            $netPayable = DecimalMath::sub(DecimalMath::add($subtotal, $taxTotal), $whtTotal);

            $billNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'supplier_bill',
                'BILL',
                (int) date('Y', strtotime($billDate))
            );

            $billId = DB::table('supplier_bills')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'bill_number' => $billNumber,
                'supplier_invoice_ref' => $payload['supplier_invoice_ref'],
                'supplier_id' => $supplier->id,
                'bill_date' => $billDate,
                'due_date' => $payload['due_date'] ?? $billDate,
                'currency_code' => $currency,
                'exchange_rate' => $rate,
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'wht_total' => $whtTotal,
                'net_payable' => $netPayable,
                'amount_paid' => '0.0000',
                'balance_due' => $netPayable,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lines = [
                [
                    'account_id' => (int) $payload['expense_account_id'],
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'debit_transaction' => $subtotal,
                    'description' => "Bill {$billNumber} — {$supplier->name}",
                ],
                [
                    'account_id' => (int) $supplier->payable_account_id,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'credit_transaction' => $netPayable,
                    'description' => "AP: {$supplier->name}",
                ],
            ];

            if (DecimalMath::of($taxTotal)->isPositive()) {
                $inputVatId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '1300')->value('id');
                $lines[] = [
                    'account_id' => $inputVatId,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'debit_transaction' => $taxTotal,
                    'description' => 'Input VAT Receivable',
                ];
            }

            if (DecimalMath::of($whtTotal)->isPositive()) {
                $whtPayableId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '2110')->value('id');
                $lines[] = [
                    'account_id' => $whtPayableId,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'credit_transaction' => $whtTotal,
                    'description' => 'Withholding Tax Payable',
                ];
            }

            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $billDate,
                'description' => "Supplier Bill {$billNumber} — {$supplier->name}",
                'reference' => $billNumber,
                'source_type' => 'supplier_bills',
                'source_id' => $billId,
                'posting_component' => 'payable',
                'idempotency_key' => $payload['idempotency_key'] ?? "bill-{$billId}-post",
                'lines' => $lines,
            ]);

            return DB::table('supplier_bills')->where('id', $billId)->firstOrFail();
        });
    }

    /**
     * Posts a Supplier Payment: Dr Accounts Payable | Cr Bank.
     *
     * @param  array<string, mixed>  $payload
     */
    public function paySupplierBill(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $payload): object {
            $bill = DB::table('supplier_bills')
                ->where('organisation_id', $orgId)
                ->where('id', $payload['supplier_bill_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $supplier = DB::table('suppliers')->where('id', $bill->supplier_id)->firstOrFail();
            $amount = DecimalMath::round4($payload['amount']);

            if (DecimalMath::of($amount)->isGreaterThan(DecimalMath::of((string) $bill->balance_due))) {
                throw ValidationException::withMessages(['amount' => ['Payment exceeds bill balance due.']]);
            }

            $payDate = $payload['payment_date'];
            $payNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'supplier_payment',
                'PAY',
                (int) date('Y', strtotime($payDate))
            );

            $paymentId = DB::table('supplier_payments')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'payment_number' => $payNumber,
                'supplier_id' => $supplier->id,
                'bank_gl_account_id' => (int) $payload['bank_gl_account_id'],
                'payment_date' => $payDate,
                'currency_code' => $bill->currency_code,
                'exchange_rate' => $bill->exchange_rate,
                'amount' => $amount,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('payment_allocations')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'supplier_payment_id' => $paymentId,
                'supplier_bill_id' => $bill->id,
                'allocated_amount' => $amount,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $newPaid = DecimalMath::add((string) $bill->amount_paid, $amount);
            $newBalance = DecimalMath::sub((string) $bill->net_payable, $newPaid);

            DB::table('supplier_bills')->where('id', $bill->id)->update([
                'amount_paid' => $newPaid,
                'balance_due' => $newBalance,
                'status' => $newBalance === '0.0000' ? 'paid' : 'partially_paid',
                'updated_at' => now(),
            ]);

            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $payDate,
                'description' => "Supplier Payment {$payNumber} for {$bill->bill_number}",
                'reference' => $payNumber,
                'source_type' => 'supplier_payments',
                'source_id' => $paymentId,
                'posting_component' => 'payment',
                'idempotency_key' => $payload['idempotency_key'] ?? "pay-{$paymentId}-post",
                'lines' => [
                    [
                        'account_id' => (int) $supplier->payable_account_id,
                        'transaction_currency' => $bill->currency_code,
                        'exchange_rate' => (string) $bill->exchange_rate,
                        'debit_transaction' => $amount,
                    ],
                    [
                        'account_id' => (int) $payload['bank_gl_account_id'],
                        'transaction_currency' => $bill->currency_code,
                        'exchange_rate' => (string) $bill->exchange_rate,
                        'credit_transaction' => $amount,
                    ],
                ],
            ]);

            return DB::table('supplier_payments')->where('id', $paymentId)->firstOrFail();
        });
    }
}
