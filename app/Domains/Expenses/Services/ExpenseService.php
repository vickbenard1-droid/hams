<?php

declare(strict_types=1);

namespace App\Domains\Expenses\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\SequenceGeneratorService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;

final class ExpenseService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
        private readonly SequenceGeneratorService $sequenceGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordAndPostExpense(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $payload): object {
            $category = DB::table('expense_categories')
                ->where('organisation_id', $orgId)
                ->where('id', $payload['category_id'])
                ->firstOrFail();

            $date = $payload['expense_date'];
            $amount = DecimalMath::round4($payload['amount']);
            $tax = DecimalMath::round4($payload['tax_amount'] ?? '0');
            $total = DecimalMath::add($amount, $tax);
            $currency = strtoupper($payload['currency_code'] ?? 'NGN');
            $rate = (string) ($payload['exchange_rate'] ?? '1.00000000');

            $expNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'expense',
                'EXP',
                (int) date('Y', strtotime($date))
            );

            $expId = DB::table('expenses')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'expense_number' => $expNumber,
                'category_id' => $category->id,
                'bank_gl_account_id' => (int) $payload['bank_gl_account_id'],
                'expense_date' => $date,
                'currency_code' => $currency,
                'exchange_rate' => $rate,
                'amount' => $amount,
                'tax_amount' => $tax,
                'total_amount' => $total,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lines = [
                [
                    'account_id' => (int) $category->expense_account_id,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'debit_transaction' => $amount,
                    'description' => "Expense {$expNumber} — {$category->name}",
                ],
                [
                    'account_id' => (int) $payload['bank_gl_account_id'],
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'credit_transaction' => $total,
                    'description' => "Payment for {$expNumber}",
                ],
            ];

            if (DecimalMath::of($tax)->isPositive()) {
                $inputVatId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '1300')->value('id');
                $lines[] = [
                    'account_id' => $inputVatId,
                    'transaction_currency' => $currency,
                    'exchange_rate' => $rate,
                    'debit_transaction' => $tax,
                    'description' => 'Input VAT',
                ];
            }

            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $date,
                'description' => "Expense {$expNumber} — {$category->name}",
                'reference' => $expNumber,
                'source_type' => 'expenses',
                'source_id' => $expId,
                'posting_component' => 'expense',
                'idempotency_key' => $payload['idempotency_key'] ?? "exp-{$expId}-post",
                'lines' => $lines,
            ]);

            return DB::table('expenses')->find($expId);
        });
    }
}
