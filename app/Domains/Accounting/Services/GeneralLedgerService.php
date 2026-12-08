<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;

final class GeneralLedgerService
{
    /**
     * Returns chronological posted ledger lines for an account with exact running balances.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAccountLedger(int $organisationId, int $accountId, ?string $fromDate = null, ?string $toDate = null): array
    {
        $query = DB::table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->where('jel.organisation_id', $organisationId)
            ->where('jel.account_id', $accountId)
            ->where('je.status', 'posted')
            ->orderBy('je.posting_date')
            ->orderBy('je.id')
            ->orderBy('jel.line_number')
            ->select(
                'je.id as journal_entry_id',
                'je.journal_number',
                'je.posting_date',
                'je.entry_type',
                'je.description as journal_description',
                'jel.description as line_description',
                'jel.transaction_currency',
                'jel.exchange_rate',
                'jel.debit_transaction',
                'jel.credit_transaction',
                'jel.debit_functional',
                'jel.credit_functional'
            );

        if ($fromDate !== null) {
            $query->where('je.posting_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $query->where('je.posting_date', '<=', $toDate);
        }

        $runningSigned = '0.0000';
        $result = [];

        foreach ($query->get() as $row) {
            $delta = DecimalMath::sub((string) $row->debit_functional, (string) $row->credit_functional);
            $runningSigned = DecimalMath::add($runningSigned, $delta);

            $result[] = [
                'journal_entry_id' => (int) $row->journal_entry_id,
                'journal_number' => $row->journal_number,
                'posting_date' => $row->posting_date,
                'entry_type' => $row->entry_type,
                'description' => $row->line_description ?? $row->journal_description,
                'transaction_currency' => $row->transaction_currency,
                'debit_functional' => DecimalMath::round4((string) $row->debit_functional),
                'credit_functional' => DecimalMath::round4((string) $row->credit_functional),
                'signed_running_balance' => $runningSigned,
            ];
        }

        return $result;
    }
}
