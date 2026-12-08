<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Domains\Audit\Services\AuditOutboxService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PeriodManagementService
{
    public function __construct(
        private readonly AuditOutboxService $auditOutbox,
        private readonly JournalPostingService $postingService,
    ) {}

    public function createFinancialYearWithPeriods(
        ExecutionContext $ctx,
        string $name,
        string $startDate,
        string $endDate
    ): object {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $name, $startDate, $endDate): object {
            $fyId = DB::table('financial_years')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'name' => $name,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $cursor = Carbon::parse($startDate)->startOfMonth();
            $end = Carbon::parse($endDate);
            $periodNum = 1;

            while ($cursor->lte($end) && $periodNum <= 12) {
                $pStart = $cursor->copy()->startOfMonth();
                $pEnd = $cursor->copy()->endOfMonth();
                if ($pEnd->gt($end)) {
                    $pEnd = $end->copy();
                }

                DB::table('accounting_periods')->insert([
                    'tenant_id' => $ctx->tenantId,
                    'organisation_id' => $orgId,
                    'financial_year_id' => $fyId,
                    'period_number' => $periodNum,
                    'is_adjustment_period' => false,
                    'name' => $pStart->format('M Y'),
                    'start_date' => $pStart->toDateString(),
                    'end_date' => $pEnd->toDateString(),
                    'status' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $cursor->addMonth();
                $periodNum++;
            }

            // Period 13: Year-End Adjustment Period (explicitly excluded from operational date lookups)
            DB::table('accounting_periods')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'financial_year_id' => $fyId,
                'period_number' => 13,
                'is_adjustment_period' => true,
                'name' => "{$name} — Period 13 Adjustments",
                'start_date' => $end->toDateString(),
                'end_date' => $end->toDateString(),
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('financial_years')->where('id', $fyId)->firstOrFail();
        });
    }

    public function lockPeriod(ExecutionContext $ctx, int $periodId): void
    {
        $orgId = (int) $ctx->organisationId;
        DB::transaction(function () use ($ctx, $orgId, $periodId): void {
            DB::table('accounting_periods')
                ->where('organisation_id', $orgId)
                ->where('id', $periodId)
                ->update([
                    'status' => 'locked',
                    'locked_by' => $ctx->actingUserId,
                    'locked_at' => now(),
                    'updated_at' => now(),
                ]);

            $this->auditOutbox->recordAuditInTransaction(
                $ctx->tenantId,
                $orgId,
                $ctx->actingUserId,
                $ctx->delegationId,
                'period.locked',
                'accounting_periods',
                $periodId,
                null,
                ['status' => 'locked']
            );
        });
    }

    public function reopenPeriod(
        ExecutionContext $ctx,
        int $periodId,
        int $requestedBy,
        int $approvedBy,
        string $reason,
        string $newStatus = 'open'
    ): void {
        if ($requestedBy === $approvedBy) {
            throw ValidationException::withMessages(['approved_by' => ['SOD_VIOLATION: Period reopening requires dual approval (requester != approver).']]);
        }

        $orgId = (int) $ctx->organisationId;

        DB::transaction(function () use ($ctx, $orgId, $periodId, $requestedBy, $approvedBy, $reason, $newStatus): void {
            $period = DB::table('accounting_periods')
                ->where('organisation_id', $orgId)
                ->where('id', $periodId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($period->status === 'open') {
                throw ValidationException::withMessages(['accounting_period_id' => ['Period is already open.']]);
            }

            $auditId = $this->auditOutbox->recordAuditInTransaction(
                $ctx->tenantId,
                $orgId,
                $approvedBy,
                $ctx->delegationId,
                'period.reopened',
                'accounting_periods',
                $periodId,
                ['status' => $period->status],
                ['status' => $newStatus, 'reason' => $reason]
            );

            DB::table('period_reopen_logs')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'accounting_period_id' => $periodId,
                'previous_status' => $period->status,
                'new_status' => $newStatus,
                'requested_by' => $requestedBy,
                'requested_at' => now(),
                'approved_by' => $approvedBy,
                'approved_at' => now(),
                'reason' => $reason,
                'audit_log_id' => $auditId,
                'reopened_at' => now(),
            ]);

            DB::table('accounting_periods')
                ->where('id', $periodId)
                ->update([
                    'status' => $newStatus,
                    'locked_by' => null,
                    'locked_at' => null,
                    'updated_at' => now(),
                ]);
        });
    }

    public function closeFinancialYear(
        ExecutionContext $ctx,
        int $financialYearId,
        int $journalId,
        int $retainedEarningsAccountId,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;
        $fy = DB::table('financial_years')->where('organisation_id', $orgId)->where('id', $financialYearId)->firstOrFail();
        $period13 = DB::table('accounting_periods')
            ->where('organisation_id', $orgId)
            ->where('financial_year_id', $financialYearId)
            ->where('is_adjustment_period', true)
            ->firstOrFail();

        $periodIds = DB::table('accounting_periods')
            ->where('organisation_id', $orgId)
            ->where('financial_year_id', $financialYearId)
            ->pluck('id');

        $pnlBalances = DB::table('account_balances as ab')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'ab.account_id')
            ->where('ab.organisation_id', $orgId)
            ->whereIn('ab.accounting_period_id', $periodIds)
            ->whereIn('coa.account_type', ['revenue', 'expense'])
            ->select('coa.id as account_id', 'ab.signed_closing_functional')
            ->get();

        $byAccount = [];
        foreach ($pnlBalances as $row) {
            $id = (int) $row->account_id;
            $byAccount[$id] = DecimalMath::add($byAccount[$id] ?? '0.0000', (string) $row->signed_closing_functional);
        }

        $org = DB::table('organisations')->where('id', $orgId)->firstOrFail();
        $lines = [];
        $netSigned = '0.0000'; // Negative = Net Profit (Credit), Positive = Net Loss (Debit)

        foreach ($byAccount as $accountId => $signedBal) {
            if ($signedBal === '0.0000') {
                continue;
            }
            $netSigned = DecimalMath::add($netSigned, $signedBal);
            if (DecimalMath::of($signedBal)->isNegative()) {
                // Credit balance (Revenue) -> Debit to close
                $amt = DecimalMath::of($signedBal)->abs()->__toString();
                $lines[] = [
                    'account_id' => $accountId,
                    'transaction_currency' => $org->functional_currency,
                    'debit_transaction' => $amt,
                ];
            } else {
                // Debit balance (Expense) -> Credit to close
                $lines[] = [
                    'account_id' => $accountId,
                    'transaction_currency' => $org->functional_currency,
                    'credit_transaction' => $signedBal,
                ];
            }
        }

        if ($netSigned !== '0.0000') {
            if (DecimalMath::of($netSigned)->isNegative()) {
                // Net Profit -> Credit Retained Earnings
                $lines[] = [
                    'account_id' => $retainedEarningsAccountId,
                    'transaction_currency' => $org->functional_currency,
                    'credit_transaction' => DecimalMath::of($netSigned)->abs()->__toString(),
                ];
            } else {
                // Net Loss -> Debit Retained Earnings
                $lines[] = [
                    'account_id' => $retainedEarningsAccountId,
                    'transaction_currency' => $org->functional_currency,
                    'debit_transaction' => $netSigned,
                ];
            }
        }

        $closingJournal = $this->postingService->post($ctx, [
            'journal_id' => $journalId,
            'accounting_period_id' => $period13->id,
            'posting_date' => $fy->end_date,
            'entry_type' => 'closing',
            'description' => "Year-End Closing Entry for {$fy->name}",
            'idempotency_key' => $idempotencyKey,
            'lines' => $lines,
        ]);

        DB::table('accounting_periods')
            ->where('organisation_id', $orgId)
            ->where('financial_year_id', $financialYearId)
            ->update(['status' => 'locked', 'locked_by' => $ctx->actingUserId, 'locked_at' => now()]);

        DB::table('financial_years')
            ->where('id', $financialYearId)
            ->update([
                'status' => 'closed',
                'closing_journal_entry_id' => $closingJournal->id,
                'closed_by' => $ctx->actingUserId,
                'closed_at' => now(),
            ]);

        return $closingJournal;
    }
}
