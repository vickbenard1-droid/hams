<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Domains\Tenancy\Context\ExecutionContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * V3.2 Controlled Journal Reversal Service.
 * Original posted journal remains 100% immutable; reversal is linked via reverses_journal_entry_id & journal_adjustments.
 */
final class JournalReversalService
{
    public function __construct(
        private readonly JournalPostingService $postingService
    ) {}

    public function reverse(
        ExecutionContext $ctx,
        int $originalJournalEntryId,
        string $reversalDate,
        string $reason,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;

        $original = DB::table('journal_entries')
            ->where('organisation_id', $orgId)
            ->where('id', $originalJournalEntryId)
            ->firstOrFail();

        if ($original->status !== 'posted') {
            throw ValidationException::withMessages(['journal_entry_id' => ['Only posted journals can be reversed.']]);
        }

        $alreadyReversed = DB::table('journal_entries')
            ->where('reverses_journal_entry_id', $original->id)
            ->exists();

        if ($alreadyReversed) {
            throw ValidationException::withMessages(['journal_entry_id' => ['ALREADY_REVERSED: This journal has already been reversed.']]);
        }

        $origLines = DB::table('journal_entry_lines')
            ->where('journal_entry_id', $original->id)
            ->orderBy('line_number')
            ->get();

        $mirrorLines = [];
        foreach ($origLines as $line) {
            $mirrorLines[] = [
                'account_id' => (int) $line->account_id,
                'transaction_currency' => $line->transaction_currency,
                'exchange_rate' => (string) $line->exchange_rate,
                'debit_transaction' => (string) $line->credit_transaction,
                'credit_transaction' => (string) $line->debit_transaction,
                'debit_functional' => (string) $line->credit_functional,
                'credit_functional' => (string) $line->debit_functional,
                'description' => 'Reversal: '.($line->description ?? $original->journal_number),
            ];
        }

        $reversal = $this->postingService->post($ctx, [
            'journal_id' => (int) $original->journal_id,
            'posting_date' => $reversalDate,
            'transaction_date' => $reversalDate,
            'description' => "Reversal of {$original->journal_number}: {$reason}",
            'reference' => $original->journal_number,
            'entry_type' => 'reversal',
            'branch_id' => (int) $original->branch_id,
            'reverses_journal_entry_id' => $original->id,
            'reversal_reason' => $reason,
            'idempotency_key' => $idempotencyKey,
            'lines' => $mirrorLines,
        ]);

        DB::table('journal_adjustments')->insertOrIgnore([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $orgId,
            'original_journal_entry_id' => $original->id,
            'corrective_journal_entry_id' => $reversal->id,
            'adjustment_type' => 'full_reversal',
            'reason' => $reason,
            'created_by' => $ctx->actingUserId ?? 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $reversal;
    }
}
