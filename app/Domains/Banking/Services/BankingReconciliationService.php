<?php

declare(strict_types=1);

namespace App\Domains\Banking\Services;

use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BankingReconciliationService
{
    /**
     * Creates and optionally finalises a Bank Reconciliation.
     * V3.2 Rule (AT-19): Cannot finalise unless difference == 0.0000.
     */
    public function reconcile(
        ExecutionContext $ctx,
        int $bankAccountId,
        string $statementDate,
        string $statementEndingBalance,
        bool $finalise = false
    ): object {
        $orgId = (int) $ctx->organisationId;

        $bankAccount = DB::table('bank_accounts')
            ->where('organisation_id', $orgId)
            ->where('id', $bankAccountId)
            ->firstOrFail();

        $glBalances = DB::table('account_balances')
            ->where('organisation_id', $orgId)
            ->where('account_id', $bankAccount->gl_account_id)
            ->pluck('signed_closing_functional');

        $bookEnding = '0.0000';
        foreach ($glBalances as $bal) {
            $bookEnding = DecimalMath::add($bookEnding, (string) $bal);
        }

        $stmtEnding = DecimalMath::round4($statementEndingBalance);
        $diff = DecimalMath::sub($stmtEnding, $bookEnding);

        if ($finalise && $diff !== '0.0000') {
            throw ValidationException::withMessages([
                'statement_ending_balance' => ["RECONCILIATION_UNBALANCED: Difference ({$diff}) must be 0.0000 to finalise."],
            ]);
        }

        $id = DB::table('bank_reconciliations')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $orgId,
            'bank_account_id' => $bankAccount->id,
            'statement_date' => $statementDate,
            'statement_ending_balance' => $stmtEnding,
            'book_ending_balance' => $bookEnding,
            'difference' => $diff,
            'status' => $finalise ? 'finalised' : 'in_progress',
            'finalised_by' => $finalise ? $ctx->actingUserId : null,
            'finalised_at' => $finalise ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('bank_reconciliations')->find($id);
    }
}
