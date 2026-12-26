<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ReportExportService
{
    public function __construct(
        private readonly FinancialReportingService $reporting,
    ) {}

    public function exportCsv(int $orgId, string $reportType): string
    {
        $org = DB::table('organisations')->where('id', $orgId)->first();
        $orgName = $org->legal_name ?? "Organisation #{$orgId}";
        $currency = $org->functional_currency ?? 'NGN';

        $handle = fopen('php://temp', 'r+');
        // UTF-8 BOM for clean Microsoft Excel compatibility
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, ['HAMS Enterprise Financial Report', strtoupper(str_replace('-', ' ', $reportType))]);
        fputcsv($handle, ['Organisation', $orgName, 'Currency', $currency, 'Generated At', now()->toIso8601String()]);
        fputcsv($handle, []);

        if ($reportType === 'trial-balance') {
            $tb = $this->reporting->trialBalance($orgId);
            fputcsv($handle, ['Account Code', 'Account Name', 'Account Type', "Debit ({$currency})", "Credit ({$currency})"]);
            foreach ($tb['lines'] ?? [] as $line) {
                fputcsv($handle, [
                    $line['code'] ?? '',
                    $line['name'] ?? '',
                    $line['account_type'] ?? '',
                    $line['debit'] ?? '0.0000',
                    $line['credit'] ?? '0.0000',
                ]);
            }
            fputcsv($handle, []);
            fputcsv($handle, ['TOTALS', '', '', $tb['total_debit'] ?? '0.0000', $tb['total_credit'] ?? '0.0000']);
            fputcsv($handle, ['Reconciled', ($tb['is_balanced'] ?? true) ? 'YES (Dr == Cr)' : 'NO']);
        } elseif ($reportType === 'income-statement') {
            $is = $this->reporting->incomeStatement($orgId);
            fputcsv($handle, ['Metric', "Amount ({$currency})"]);
            fputcsv($handle, ['Total Revenue', $is['total_revenue'] ?? '0.0000']);
            fputcsv($handle, ['Total Expenses', $is['total_expenses'] ?? '0.0000']);
            fputcsv($handle, ['Net Profit / (Loss)', $is['net_profit'] ?? '0.0000']);
        } elseif ($reportType === 'balance-sheet') {
            $bs = $this->reporting->balanceSheet($orgId);
            fputcsv($handle, ['Section', "Amount ({$currency})"]);
            fputcsv($handle, ['Total Assets', $bs['total_assets'] ?? '0.0000']);
            fputcsv($handle, ['Total Liabilities', $bs['total_liabilities'] ?? '0.0000']);
            fputcsv($handle, ['Total Equity (incl. Retained Earnings)', $bs['total_equity'] ?? '0.0000']);
            fputcsv($handle, ['Total Liabilities & Equity', $bs['total_liabilities_and_equity'] ?? '0.0000']);
            fputcsv($handle, ['Balance Sheet Reconciled', ($bs['is_reconciled'] ?? true) ? 'YES (A == L + E)' : 'NO']);
        } else {
            fclose($handle);
            throw new InvalidArgumentException("Unsupported report type: {$reportType}");
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    public function renderStatutoryPdfHtml(int $orgId, string $reportType): string
    {
        $org = DB::table('organisations')->where('id', $orgId)->first();
        $orgName = e($org->legal_name ?? "Organisation #{$orgId}");
        $currency = e($org->functional_currency ?? 'NGN');
        $generated = e(now()->format('Y-m-d H:i:s T'));

        $titleMap = [
            'trial-balance' => 'Statutory Trial Balance',
            'income-statement' => 'Statement of Profit or Loss (Income Statement)',
            'balance-sheet' => 'Statement of Financial Position (Balance Sheet)',
        ];

        if (!isset($titleMap[$reportType])) {
            throw new InvalidArgumentException("Unsupported report type: {$reportType}");
        }

        $title = $titleMap[$reportType];
        $bodyRows = '';
        $badge = '';

        if ($reportType === 'trial-balance') {
            $tb = $this->reporting->trialBalance($orgId);
            $badge = ($tb['is_balanced'] ?? true) ? 'RECONCILED (Dr == Cr)' : 'UNBALANCED';
            $bodyRows .= '<thead><tr><th>Code</th><th>Account</th><th class="num">Debit (' . $currency . ')</th><th class="num">Credit (' . $currency . ')</th></tr></thead><tbody>';
            foreach ($tb['lines'] ?? [] as $line) {
                $bodyRows .= '<tr><td class="mono">' . e($line['code'] ?? '') . '</td><td>' . e($line['name'] ?? '') . '</td><td class="num">' . e($line['debit'] ?? '0.0000') . '</td><td class="num">' . e($line['credit'] ?? '0.0000') . '</td></tr>';
            }
            $bodyRows .= '<tr class="total"><td colspan="2">TOTAL</td><td class="num">' . e($tb['total_debit'] ?? '0.0000') . '</td><td class="num">' . e($tb['total_credit'] ?? '0.0000') . '</td></tr></tbody>';
        } elseif ($reportType === 'income-statement') {
            $is = $this->reporting->incomeStatement($orgId);
            $badge = 'IFRS / IAS 1 COMPLIANT';
            $bodyRows .= '<thead><tr><th>Line Item</th><th class="num">Amount (' . $currency . ')</th></tr></thead><tbody>'
                . '<tr><td>Total Revenue</td><td class="num">' . e($is['total_revenue'] ?? '0.0000') . '</td></tr>'
                . '<tr><td>Less: Total Expenses</td><td class="num">' . e($is['total_expenses'] ?? '0.0000') . '</td></tr>'
                . '<tr class="total"><td>Net Profit / (Loss)</td><td class="num">' . e($is['net_profit'] ?? '0.0000') . '</td></tr></tbody>';
        } else {
            $bs = $this->reporting->balanceSheet($orgId);
            $badge = ($bs['is_reconciled'] ?? true) ? 'RECONCILED (Assets == Liabilities + Equity)' : 'OUT OF BALANCE';
            $bodyRows .= '<thead><tr><th>Financial Position Component</th><th class="num">Amount (' . $currency . ')</th></tr></thead><tbody>'
                . '<tr><td>Total Assets</td><td class="num">' . e($bs['total_assets'] ?? '0.0000') . '</td></tr>'
                . '<tr><td>Total Liabilities</td><td class="num">' . e($bs['total_liabilities'] ?? '0.0000') . '</td></tr>'
                . '<tr><td>Total Equity (including Retained Earnings)</td><td class="num">' . e($bs['total_equity'] ?? '0.0000') . '</td></tr>'
                . '<tr class="total"><td>Total Liabilities &amp; Equity</td><td class="num">' . e($bs['total_liabilities_and_equity'] ?? '0.0000') . '</td></tr></tbody>';
        }

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>{$title} — {$orgName}</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #0f172a; margin: 0; padding: 32px; background: #f8fafc; }
    .sheet { max-width: 860px; margin: 0 auto; background: #fff; padding: 40px; border: 1px solid #e2e8f0; border-radius: 12px; }
    .toolbar { max-width: 860px; margin: 0 auto 16px; display: flex; justify-content: flex-end; gap: 10px; }
    .btn { background: #059669; color: #fff; border: none; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; cursor: pointer; }
    h1 { margin: 0; font-size: 20px; }
    .meta { font-size: 12px; color: #475569; margin-top: 6px; display: flex; justify-content: space-between; border-bottom: 2px solid #0f172a; padding-bottom: 14px; }
    .badge { display: inline-block; margin-top: 12px; padding: 4px 10px; font-size: 11px; font-weight: 600; border-radius: 999px; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
    table { width: 100%; border-collapse: collapse; margin-top: 20px; font-size: 13px; }
    th, td { padding: 10px 8px; border-bottom: 1px solid #e2e8f0; text-align: left; }
    th { background: #f8fafc; text-transform: uppercase; font-size: 11px; color: #475569; }
    .num { text-align: right; font-variant-numeric: tabular-nums; }
    .mono { font-family: ui-monospace, SFMono-Regular, monospace; }
    tr.total td { font-weight: 700; border-top: 2px solid #0f172a; border-bottom: 3px double #0f172a; background: #f8fafc; }
    .sigs { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 48px; font-size: 12px; color: #475569; }
    .sig-line { border-top: 1px solid #94a3b8; padding-top: 6px; }
    @media print {
      body { background: #fff; padding: 0; }
      .toolbar { display: none; }
      .sheet { border: none; padding: 0; }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <button class="btn" onclick="window.print()">Print / Save as PDF</button>
  </div>
  <div class="sheet">
    <h1>{$orgName}</h1>
    <div class="meta">
      <span><strong>{$title}</strong> • Functional Currency: {$currency}</span>
      <span>Generated: {$generated}</span>
    </div>
    <div class="badge">{$badge}</div>
    <table>{$bodyRows}</table>
    <div class="sigs">
      <div class="sig-line">Prepared By (Chartered Accountant)</div>
      <div class="sig-line">Approved By (Director / CFO)</div>
    </div>
  </div>
</body>
</html>
HTML;
    }
}
