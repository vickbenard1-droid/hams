<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;

/**
 * V3.2 Financial Reporting Engine (Trial Balance, Income Statement, Balance Sheet).
 * Reconciles 100% to authoritative posted account_balances.
 */
final class FinancialReportingService
{
    /**
     * @return array<string, mixed>
     */
    public function trialBalance(int $organisationId): array
    {
        $rows = DB::table('account_balances as ab')
            ->join('chart_of_accounts as coa', 'coa.id', '=', 'ab.account_id')
            ->where('ab.organisation_id', $organisationId)
            ->select('coa.id', 'coa.code', 'coa.name', 'coa.account_type', 'ab.closing_debit', 'ab.closing_credit')
            ->orderBy('coa.code')
            ->get();

        $byAccount = [];
        foreach ($rows as $r) {
            $code = $r->code;
            if (! isset($byAccount[$code])) {
                $byAccount[$code] = [
                    'account_id' => (int) $r->id,
                    'code' => $code,
                    'name' => $r->name,
                    'account_type' => $r->account_type,
                    'debit' => '0.0000',
                    'credit' => '0.0000',
                ];
            }
            $byAccount[$code]['debit'] = DecimalMath::add($byAccount[$code]['debit'], (string) $r->closing_debit);
            $byAccount[$code]['credit'] = DecimalMath::add($byAccount[$code]['credit'], (string) $r->closing_credit);
        }

        $totalDebit = '0.0000';
        $totalCredit = '0.0000';
        $lines = [];

        foreach ($byAccount as $acc) {
            $net = DecimalMath::sub($acc['debit'], $acc['credit']);
            $dr = DecimalMath::of($net)->isPositive() ? $net : '0.0000';
            $cr = DecimalMath::of($net)->isNegative() ? DecimalMath::of($net)->abs()->__toString() : '0.0000';
            $dr = DecimalMath::round4($dr);
            $cr = DecimalMath::round4($cr);

            $totalDebit = DecimalMath::add($totalDebit, $dr);
            $totalCredit = DecimalMath::add($totalCredit, $cr);

            $lines[] = [
                'account_id' => $acc['account_id'],
                'code' => $acc['code'],
                'name' => $acc['name'],
                'account_type' => $acc['account_type'],
                'debit' => $dr,
                'credit' => $cr,
            ];
        }

        return [
            'lines' => $lines,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'is_balanced' => $totalDebit === $totalCredit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function incomeStatement(int $organisationId): array
    {
        $tb = $this->trialBalance($organisationId);
        $totalRevenue = '0.0000';
        $totalExpenses = '0.0000';

        foreach ($tb['lines'] as $line) {
            if ($line['account_type'] === 'revenue') {
                $totalRevenue = DecimalMath::add($totalRevenue, DecimalMath::sub($line['credit'], $line['debit']));
            } elseif ($line['account_type'] === 'expense') {
                $totalExpenses = DecimalMath::add($totalExpenses, DecimalMath::sub($line['debit'], $line['credit']));
            }
        }

        $netProfit = DecimalMath::sub($totalRevenue, $totalExpenses);

        return [
            'total_revenue' => $totalRevenue,
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function balanceSheet(int $organisationId): array
    {
        $tb = $this->trialBalance($organisationId);
        $is = $this->incomeStatement($organisationId);

        $totalAssets = '0.0000';
        $totalLiabilities = '0.0000';
        $totalEquity = '0.0000';

        foreach ($tb['lines'] as $line) {
            if ($line['account_type'] === 'asset') {
                $totalAssets = DecimalMath::add($totalAssets, DecimalMath::sub($line['debit'], $line['credit']));
            } elseif ($line['account_type'] === 'liability') {
                $totalLiabilities = DecimalMath::add($totalLiabilities, DecimalMath::sub($line['credit'], $line['debit']));
            } elseif ($line['account_type'] === 'equity') {
                $totalEquity = DecimalMath::add($totalEquity, DecimalMath::sub($line['credit'], $line['debit']));
            }
        }

        $totalEquityWithCurrentEarnings = DecimalMath::add($totalEquity, $is['net_profit']);
        $liabilitiesPlusEquity = DecimalMath::add($totalLiabilities, $totalEquityWithCurrentEarnings);

        return [
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'current_year_earnings' => $is['net_profit'],
            'total_liabilities_and_equity' => $liabilitiesPlusEquity,
            'is_reconciled' => $totalAssets === $liabilitiesPlusEquity,
        ];
    }
}
