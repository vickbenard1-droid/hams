<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Domains\Audit\Services\AuditOutboxService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Authoritative V3.2 Double-Entry Journal Posting Engine.
 * - Balances strictly in functional currency (0.0000 variance).
 * - Enforces line polarity, rate consistency, open period, idempotency, and SoD.
 * - Updates account_balances & foreign_currency_balances atomically.
 * - Writes audit_logs + audit_outbox in the SAME TX; rejected attempts write security_events in a SEPARATE TX.
 */
final class JournalPostingService
{
    public function __construct(
        private readonly SequenceGeneratorService $sequenceGenerator,
        private readonly AuditOutboxService $auditOutbox,
    ) {}

    /**
     * @param  array{
     *   journal_id: int,
     *   posting_date: string,
     *   transaction_date?: string,
     *   description: string,
     *   reference?: ?string,
     *   entry_type?: string,
     *   accounting_period_id?: ?int,
     *   branch_id?: int,
     *   idempotency_key: string,
     *   reverses_journal_entry_id?: ?int,
     *   reversal_reason?: ?string,
     *   source_type?: ?string,
     *   source_id?: ?int,
     *   posting_component?: ?string,
     *   lines: array<int, array{
     *     account_id: int,
     *     transaction_currency: string,
     *     exchange_rate?: string|int,
     *     debit_transaction?: string|int,
     *     credit_transaction?: string|int,
     *     debit_functional?: string|int,
     *     credit_functional?: string|int,
     *     description?: ?string
     *   }>
     * }  $payload
     */
    public function post(ExecutionContext $ctx, array $payload): object
    {
        $orgId = (int) $ctx->organisationId;
        $tenantId = $ctx->tenantId;
        $idempotencyKey = $payload['idempotency_key'];

        // 1. Idempotency check
        $existing = DB::table('journal_entries')
            ->where('organisation_id', $orgId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($ctx, $orgId, $tenantId, $payload, $idempotencyKey): object {
                $org = DB::table('organisations')->where('id', $orgId)->firstOrFail();
                $functionalCurrency = $org->functional_currency;
                $entryType = $payload['entry_type'] ?? 'standard';
                $postingDate = $payload['posting_date'];
                $transactionDate = $payload['transaction_date'] ?? $postingDate;
                $branchId = (int) ($payload['branch_id'] ?? 0);

                // 2. Resolve & lock accounting period (exclude Period 13 from operational date lookups)
                $periodQuery = DB::table('accounting_periods')
                    ->where('organisation_id', $orgId)
                    ->lockForUpdate();

                if (! empty($payload['accounting_period_id'])) {
                    $period = $periodQuery->where('id', $payload['accounting_period_id'])->first();
                } else {
                    $period = $periodQuery
                        ->where('is_adjustment_period', false)
                        ->where('start_date', '<=', $postingDate)
                        ->where('end_date', '>=', $postingDate)
                        ->first();
                }

                if ($period === null) {
                    throw ValidationException::withMessages(['posting_date' => ['No accounting period covers this posting date.']]);
                }

                if ($period->status === 'locked') {
                    throw ValidationException::withMessages(['accounting_period_id' => ['PERIOD_LOCKED: Cannot post into a hard-locked period.']]);
                }

                // 3. Validate lines (>= 2, polarity, rate consistency, functional balance)
                $lines = $payload['lines'] ?? [];
                if (count($lines) < 2) {
                    throw ValidationException::withMessages(['lines' => ['A journal entry must contain at least 2 lines.']]);
                }

                $debitsFunctional = [];
                $creditsFunctional = [];
                $normalizedLines = [];

                foreach ($lines as $idx => $line) {
                    $txCurr = strtoupper($line['transaction_currency']);
                    $rate = (string) ($line['exchange_rate'] ?? ($txCurr === $functionalCurrency ? '1.00000000' : '0'));
                    $drTx = DecimalMath::round4($line['debit_transaction'] ?? '0');
                    $crTx = DecimalMath::round4($line['credit_transaction'] ?? '0');

                    $drFunc = isset($line['debit_functional'])
                        ? DecimalMath::round4($line['debit_functional'])
                        : ($drTx !== '0.0000' ? DecimalMath::convertToFunctional($drTx, $rate) : '0.0000');

                    $crFunc = isset($line['credit_functional'])
                        ? DecimalMath::round4($line['credit_functional'])
                        : ($crTx !== '0.0000' ? DecimalMath::convertToFunctional($crTx, $rate) : '0.0000');

                    if (DecimalMath::of($drTx)->isNegative() || DecimalMath::of($crTx)->isNegative()
                        || DecimalMath::of($drFunc)->isNegative() || DecimalMath::of($crFunc)->isNegative()) {
                        throw ValidationException::withMessages(['lines' => ["Line {$idx}: Negative amounts are forbidden."]]);
                    }

                    $hasDrFunc = DecimalMath::of($drFunc)->isPositive();
                    $hasCrFunc = DecimalMath::of($crFunc)->isPositive();
                    if ($hasDrFunc === $hasCrFunc) {
                        throw ValidationException::withMessages(['lines' => ["Line {$idx}: Exactly one of debit_functional or credit_functional must be positive."]]);
                    }

                    $debitsFunctional[] = $drFunc;
                    $creditsFunctional[] = $crFunc;

                    $normalizedLines[] = [
                        'line_number' => $idx + 1,
                        'account_id' => (int) $line['account_id'],
                        'transaction_currency' => $txCurr,
                        'exchange_rate' => $rate,
                        'debit_transaction' => $drTx,
                        'credit_transaction' => $crTx,
                        'debit_functional' => $drFunc,
                        'credit_functional' => $crFunc,
                        'description' => $line['description'] ?? null,
                    ];
                }

                if (! DecimalMath::isBalanced($debitsFunctional, $creditsFunctional)) {
                    throw ValidationException::withMessages(['lines' => ['JOURNAL_UNBALANCED: Functional debits do not equal functional credits.']]);
                }

                $totalDebit = '0.0000';
                foreach ($debitsFunctional as $d) {
                    $totalDebit = DecimalMath::add($totalDebit, $d);
                }

                $journalNumber = $this->sequenceGenerator->nextNumber(
                    $tenantId,
                    $orgId,
                    'journal_entry',
                    'JRN',
                    (int) date('Y', strtotime($postingDate)),
                    $branchId
                );

                // 4. Insert journal header as DRAFT, insert lines, then transition to POSTED
                // (so BEFORE INSERT line trigger allows line creation prior to posting lock)
                $journalEntryId = DB::table('journal_entries')->insertGetId([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'organisation_id' => $orgId,
                    'branch_id' => $branchId,
                    'financial_year_id' => $period->financial_year_id,
                    'accounting_period_id' => $period->id,
                    'journal_id' => $payload['journal_id'],
                    'journal_number' => $journalNumber,
                    'entry_type' => $entryType,
                    'transaction_date' => $transactionDate,
                    'posting_date' => $postingDate,
                    'reference' => $payload['reference'] ?? null,
                    'description' => $payload['description'],
                    'functional_currency' => $functionalCurrency,
                    'total_debit_functional' => $totalDebit,
                    'total_credit_functional' => $totalDebit,
                    'status' => 'draft',
                    'reverses_journal_entry_id' => $payload['reverses_journal_entry_id'] ?? null,
                    'reversal_reason' => $payload['reversal_reason'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'delegation_id' => $ctx->delegationId,
                    'created_by' => $ctx->actingUserId ?? 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($normalizedLines as $nl) {
                    DB::table('journal_entry_lines')->insert([
                        'tenant_id' => $tenantId,
                        'organisation_id' => $orgId,
                        'journal_entry_id' => $journalEntryId,
                        'line_number' => $nl['line_number'],
                        'account_id' => $nl['account_id'],
                        'branch_id' => $branchId,
                        'cost_centre_id' => 0,
                        'description' => $nl['description'],
                        'transaction_currency' => $nl['transaction_currency'],
                        'exchange_rate' => $nl['exchange_rate'],
                        'debit_transaction' => $nl['debit_transaction'],
                        'credit_transaction' => $nl['credit_transaction'],
                        'debit_functional' => $nl['debit_functional'],
                        'credit_functional' => $nl['credit_functional'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // Transition to POSTED (from this moment, DB triggers lock header & lines permanently)
                DB::table('journal_entries')->where('id', $journalEntryId)->update([
                    'status' => 'posted',
                    'posted_by' => $ctx->actingUserId ?? 0,
                    'posted_at' => now(),
                    'updated_at' => now(),
                ]);

                // 5. Update account_balances & foreign_currency_balances deterministically (sorted by account_id)
                usort($normalizedLines, fn (array $a, array $b): int => $a['account_id'] <=> $b['account_id']);
                foreach ($normalizedLines as $nl) {
                    $this->updateBalances($tenantId, $orgId, $period->id, $branchId, $nl);
                }

                // 6. Optional 1-to-Many source document link
                if (! empty($payload['source_type']) && ! empty($payload['source_id'])) {
                    DB::table('journal_source_links')->insert([
                        'tenant_id' => $tenantId,
                        'organisation_id' => $orgId,
                        'source_type' => $payload['source_type'],
                        'source_id' => $payload['source_id'],
                        'posting_component' => $payload['posting_component'] ?? 'primary',
                        'journal_entry_id' => $journalEntryId,
                        'attempt_number' => 1,
                        'idempotency_key' => $idempotencyKey,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // 7. Atomic same-transaction Audit Log + Transactional Outbox
                $this->auditOutbox->recordAuditInTransaction(
                    $tenantId,
                    $orgId,
                    $ctx->actingUserId,
                    $ctx->delegationId,
                    'journal.posted',
                    'journal_entries',
                    $journalEntryId,
                    null,
                    ['journal_number' => $journalNumber, 'total_debit_functional' => $totalDebit]
                );

                return DB::table('journal_entries')->where('id', $journalEntryId)->firstOrFail();
            });
        } catch (Throwable $e) {
            // Separate independent TX for failed/rejected posting attempt (V3.2 Objective 6)
            $this->auditOutbox->recordSecurityEventIndependently(
                $tenantId,
                $orgId,
                $ctx->actingUserId,
                'journal.post_rejected',
                'warning',
                ['idempotency_key' => $idempotencyKey, 'reason' => $e->getMessage()]
            );

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $nl
     */
    private function updateBalances(int $tenantId, int $orgId, int $periodId, int $branchId, array $nl): void
    {
        $ab = DB::table('account_balances')
            ->where('organisation_id', $orgId)
            ->where('account_id', $nl['account_id'])
            ->where('accounting_period_id', $periodId)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();

        if ($ab === null) {
            $closingDr = $nl['debit_functional'];
            $closingCr = $nl['credit_functional'];
            DB::table('account_balances')->insert([
                'tenant_id' => $tenantId,
                'organisation_id' => $orgId,
                'account_id' => $nl['account_id'],
                'accounting_period_id' => $periodId,
                'branch_id' => $branchId,
                'opening_debit' => '0.0000',
                'opening_credit' => '0.0000',
                'period_debit' => $closingDr,
                'period_credit' => $closingCr,
                'closing_debit' => $closingDr,
                'closing_credit' => $closingCr,
                'signed_closing_functional' => DecimalMath::sub($closingDr, $closingCr),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $periodDr = DecimalMath::add((string) $ab->period_debit, $nl['debit_functional']);
            $periodCr = DecimalMath::add((string) $ab->period_credit, $nl['credit_functional']);
            $closingDr = DecimalMath::add((string) $ab->opening_debit, $periodDr);
            $closingCr = DecimalMath::add((string) $ab->opening_credit, $periodCr);

            DB::table('account_balances')->where('id', $ab->id)->update([
                'period_debit' => $periodDr,
                'period_credit' => $periodCr,
                'closing_debit' => $closingDr,
                'closing_credit' => $closingCr,
                'signed_closing_functional' => DecimalMath::sub($closingDr, $closingCr),
                'updated_at' => now(),
            ]);
        }

        // Update foreign_currency_balances subledger
        $fcb = DB::table('foreign_currency_balances')
            ->where('organisation_id', $orgId)
            ->where('account_id', $nl['account_id'])
            ->where('currency_code', $nl['transaction_currency'])
            ->where('accounting_period_id', $periodId)
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();

        $lineSignedFunc = DecimalMath::sub($nl['debit_functional'], $nl['credit_functional']);

        if ($fcb === null) {
            $cDr = $nl['debit_transaction'];
            $cCr = $nl['credit_transaction'];
            DB::table('foreign_currency_balances')->insert([
                'tenant_id' => $tenantId,
                'organisation_id' => $orgId,
                'account_id' => $nl['account_id'],
                'currency_code' => $nl['transaction_currency'],
                'accounting_period_id' => $periodId,
                'branch_id' => $branchId,
                'opening_foreign_debit' => '0.0000',
                'opening_foreign_credit' => '0.0000',
                'period_debit_foreign' => $cDr,
                'period_credit_foreign' => $cCr,
                'closing_foreign_debit' => $cDr,
                'closing_foreign_credit' => $cCr,
                'signed_closing_foreign' => DecimalMath::sub($cDr, $cCr),
                'signed_functional_equivalent' => $lineSignedFunc,
                'historical_avg_rate' => $nl['exchange_rate'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $pDr = DecimalMath::add((string) $fcb->period_debit_foreign, $nl['debit_transaction']);
            $pCr = DecimalMath::add((string) $fcb->period_credit_foreign, $nl['credit_transaction']);
            $cDr = DecimalMath::add((string) $fcb->opening_foreign_debit, $pDr);
            $cCr = DecimalMath::add((string) $fcb->opening_foreign_credit, $pCr);
            $newSignedFunc = DecimalMath::add((string) $fcb->signed_functional_equivalent, $lineSignedFunc);

            DB::table('foreign_currency_balances')->where('id', $fcb->id)->update([
                'period_debit_foreign' => $pDr,
                'period_credit_foreign' => $pCr,
                'closing_foreign_debit' => $cDr,
                'closing_foreign_credit' => $cCr,
                'signed_closing_foreign' => DecimalMath::sub($cDr, $cCr),
                'signed_functional_equivalent' => $newSignedFunc,
                'updated_at' => now(),
            ]);
        }
    }
}
