<?php

declare(strict_types=1);

namespace App\Domains\Receivables\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\SequenceGeneratorService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AccountsReceivableService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
        private readonly SequenceGeneratorService $sequenceGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createAndPostInvoice(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $payload): object {
            $customer = DB::table('customers')
                ->where('organisation_id', $orgId)
                ->where('id', $payload['customer_id'])
                ->firstOrFail();

            $currency = strtoupper($payload['currency_code'] ?? $customer->currency_code);
            $exchangeRate = (string) ($payload['exchange_rate'] ?? '1.00000000');
            $invoiceDate = $payload['invoice_date'];
            $dueDate = $payload['due_date'] ?? Carbon::parse($invoiceDate)->addDays((int) $customer->payment_terms_days)->toDateString();

            $subtotal = '0.0000';
            $taxTotal = '0.0000';
            $itemsToInsert = [];
            $journalLines = [];

            foreach ($payload['items'] as $item) {
                $qty = DecimalMath::round4($item['quantity'] ?? '1');
                $unitPrice = DecimalMath::round4($item['unit_price']);
                $discount = DecimalMath::round4($item['discount_amount'] ?? '0');
                $tax = DecimalMath::round4($item['tax_amount'] ?? '0');

                $lineNet = DecimalMath::sub(DecimalMath::mul($qty, $unitPrice), $discount);
                $lineTotal = DecimalMath::add($lineNet, $tax);

                $subtotal = DecimalMath::add($subtotal, $lineNet);
                $taxTotal = DecimalMath::add($taxTotal, $tax);

                $itemsToInsert[] = [
                    'revenue_account_id' => (int) $item['revenue_account_id'],
                    'description' => $item['description'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'line_total' => $lineTotal,
                ];

                $journalLines[] = [
                    'account_id' => (int) $item['revenue_account_id'],
                    'transaction_currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'credit_transaction' => $lineNet,
                    'description' => $item['description'],
                ];
            }

            $grandTotal = DecimalMath::add($subtotal, $taxTotal);

            array_unshift($journalLines, [
                'account_id' => (int) $customer->receivable_account_id,
                'transaction_currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'debit_transaction' => $grandTotal,
                'description' => "AR: {$customer->name}",
            ]);

            if (DecimalMath::of($taxTotal)->isPositive()) {
                $vatAccountId = (int) ($payload['output_vat_account_id'] ?? DB::table('chart_of_accounts')
                    ->where('organisation_id', $orgId)
                    ->where('code', '2100')
                    ->value('id'));

                $journalLines[] = [
                    'account_id' => $vatAccountId,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'credit_transaction' => $taxTotal,
                    'description' => 'Output VAT',
                ];
            }

            $invoiceNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'sales_invoice',
                'INV',
                (int) date('Y', strtotime($invoiceDate))
            );

            $invoiceId = DB::table('sales_invoices')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'invoice_number' => $invoiceNumber,
                'customer_id' => $customer->id,
                'invoice_type' => 'standard',
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'currency_code' => $currency,
                'exchange_rate' => $exchangeRate,
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'grand_total' => $grandTotal,
                'amount_paid' => '0.0000',
                'balance_due' => $grandTotal,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($itemsToInsert as $row) {
                DB::table('sales_invoice_items')->insert(array_merge($row, [
                    'tenant_id' => $ctx->tenantId,
                    'organisation_id' => $orgId,
                    'sales_invoice_id' => $invoiceId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }

            $salesJournalId = (int) ($payload['journal_id'] ?? DB::table('journals')
                ->where('organisation_id', $orgId)
                ->value('id'));

            $this->postingService->post($ctx, [
                'journal_id' => $salesJournalId,
                'posting_date' => $invoiceDate,
                'description' => "Sales Invoice {$invoiceNumber} — {$customer->name}",
                'reference' => $invoiceNumber,
                'source_type' => 'sales_invoices',
                'source_id' => $invoiceId,
                'posting_component' => 'revenue',
                'idempotency_key' => $payload['idempotency_key'] ?? "inv-{$invoiceId}-post",
                'lines' => $journalLines,
            ]);

            return DB::table('sales_invoices')->where('id', $invoiceId)->firstOrFail();
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function postReceiptAndAllocate(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $payload): object {
            $invoice = DB::table('sales_invoices')
                ->where('organisation_id', $orgId)
                ->where('id', $payload['sales_invoice_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $customer = DB::table('customers')->where('id', $invoice->customer_id)->firstOrFail();
            $org = DB::table('organisations')->where('id', $orgId)->firstOrFail();

            $allocatedTx = DecimalMath::round4($payload['amount']);
            if (DecimalMath::of($allocatedTx)->isGreaterThan(DecimalMath::of((string) $invoice->balance_due))) {
                throw ValidationException::withMessages(['amount' => ['Allocation exceeds invoice balance due.']]);
            }

            $receiptDate = $payload['receipt_date'];
            $receiptRate = (string) ($payload['exchange_rate'] ?? $invoice->exchange_rate);
            $invoiceRate = (string) $invoice->exchange_rate;

            $bankFunctional = DecimalMath::convertToFunctional($allocatedTx, $receiptRate);
            $arFunctional = DecimalMath::convertToFunctional($allocatedTx, $invoiceRate);
            $fxDiff = DecimalMath::sub($bankFunctional, $arFunctional);

            $receiptNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'customer_receipt',
                'RCP',
                (int) date('Y', strtotime($receiptDate))
            );

            $receiptId = DB::table('customer_receipts')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'receipt_number' => $receiptNumber,
                'customer_id' => $customer->id,
                'bank_gl_account_id' => (int) $payload['bank_gl_account_id'],
                'receipt_date' => $receiptDate,
                'payment_method' => $payload['payment_method'] ?? 'bank_transfer',
                'currency_code' => $invoice->currency_code,
                'exchange_rate' => $receiptRate,
                'amount' => $allocatedTx,
                'unallocated_amount' => '0.0000',
                'reference' => $payload['reference'] ?? $invoice->invoice_number,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('receipt_allocations')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'customer_receipt_id' => $receiptId,
                'sales_invoice_id' => $invoice->id,
                'allocated_amount' => $allocatedTx,
                'fx_gain_loss_functional' => $fxDiff,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $newPaid = DecimalMath::add((string) $invoice->amount_paid, $allocatedTx);
            $newBalance = DecimalMath::sub((string) $invoice->grand_total, $newPaid);
            $newStatus = $newBalance === '0.0000' ? 'paid' : 'partially_paid';

            DB::table('sales_invoices')->where('id', $invoice->id)->update([
                'amount_paid' => $newPaid,
                'balance_due' => $newBalance,
                'status' => $newStatus,
                'updated_at' => now(),
            ]);

            $lines = [
                [
                    'account_id' => (int) $payload['bank_gl_account_id'],
                    'transaction_currency' => $org->functional_currency,
                    'exchange_rate' => '1.00000000',
                    'debit_transaction' => $bankFunctional,
                    'debit_functional' => $bankFunctional,
                    'description' => "Receipt {$receiptNumber}",
                ],
                [
                    'account_id' => (int) $customer->receivable_account_id,
                    'transaction_currency' => $invoice->currency_code,
                    'exchange_rate' => $invoiceRate,
                    'credit_transaction' => $allocatedTx,
                    'credit_functional' => $arFunctional,
                    'description' => "Settle {$invoice->invoice_number}",
                ],
            ];

            if (DecimalMath::of($fxDiff)->isPositive()) {
                $fxGainAccId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '4900')->value('id');
                $lines[] = [
                    'account_id' => $fxGainAccId,
                    'transaction_currency' => $org->functional_currency,
                    'exchange_rate' => '1.00000000',
                    'credit_transaction' => $fxDiff,
                    'credit_functional' => $fxDiff,
                    'description' => 'Realised FX Gain',
                ];
            } elseif (DecimalMath::of($fxDiff)->isNegative()) {
                $fxLossAccId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '6900')->value('id');
                $lossAmt = DecimalMath::of($fxDiff)->abs()->__toString();
                $lines[] = [
                    'account_id' => $fxLossAccId,
                    'transaction_currency' => $org->functional_currency,
                    'exchange_rate' => '1.00000000',
                    'debit_transaction' => $lossAmt,
                    'debit_functional' => $lossAmt,
                    'description' => 'Realised FX Loss',
                ];
            }

            $journalId = (int) ($payload['journal_id'] ?? DB::table('journals')->where('organisation_id', $orgId)->value('id'));

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $receiptDate,
                'description' => "Customer Receipt {$receiptNumber} for {$invoice->invoice_number}",
                'reference' => $receiptNumber,
                'source_type' => 'customer_receipts',
                'source_id' => $receiptId,
                'posting_component' => 'receipt',
                'idempotency_key' => $payload['idempotency_key'] ?? "rcp-{$receiptId}-post",
                'lines' => $lines,
            ]);

            return DB::table('customer_receipts')->where('id', $receiptId)->firstOrFail();
        });
    }
}
