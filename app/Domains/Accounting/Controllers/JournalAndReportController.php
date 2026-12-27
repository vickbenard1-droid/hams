<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Controllers;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\GeneralLedgerService;
use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\JournalReversalService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Accounting\Services\ReportExportService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class JournalAndReportController extends Controller
{
    public function listFinancialYears(int $organisation): JsonResponse
    {
        $years = DB::table('financial_years')
            ->where('organisation_id', $organisation)
            ->orderByDesc('start_date')
            ->get();

        $periodsByYear = DB::table('accounting_periods')
            ->where('organisation_id', $organisation)
            ->orderBy('period_number')
            ->get()
            ->groupBy('financial_year_id');

        $data = $years->map(function ($fy) use ($periodsByYear) {
            $fy->periods = ($periodsByYear->get($fy->id) ?? collect())->values()->all();
            return $fy;
        })->all();

        return response()->json(['data' => $data]);
    }

    public function updatePeriodStatus(Request $request, int $organisation, int $period): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:open,soft_closed,hard_locked'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $row = DB::table('accounting_periods')
            ->where('organisation_id', $organisation)
            ->where('id', $period)
            ->first();

        if (!$row) {
            return response()->json(['message' => 'Accounting period not found.'], 404);
        }

        DB::table('accounting_periods')->where('id', $period)->update([
            'status' => $validated['status'],
            'updated_at' => now(),
        ]);

        return response()->json([
            'message' => "Period {$row->name} status updated to " . strtoupper(str_replace('_', ' ', $validated['status'])) . '.',
            'data' => DB::table('accounting_periods')->find($period),
        ]);
    }

    public function listJournals(int $organisation): JsonResponse
    {
        $entries = DB::table('journal_entries')
            ->where('organisation_id', $organisation)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['data' => $entries]);
    }

    public function createFinancialYear(Request $request, TenantContextManager $ctxMgr, PeriodManagementService $periods): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
        ]);

        $fy = $periods->createFinancialYearWithPeriods(
            $ctxMgr->require(),
            $validated['name'],
            $validated['start_date'],
            $validated['end_date']
        );

        return response()->json(['data' => $fy], 201);
    }

    public function postJournal(Request $request, TenantContextManager $ctxMgr, JournalPostingService $posting): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');
        if (empty($idempotencyKey)) {
            return response()->json(['error' => ['code' => 'IDEMPOTENCY_KEY_REQUIRED', 'message' => 'Idempotency-Key header is required.']], 400);
        }

        $payload = $request->all();
        $payload['idempotency_key'] = $idempotencyKey;

        $entry = $posting->post($ctxMgr->require(), $payload);

        return response()->json(['data' => $entry], 201);
    }

    public function bulkImportJournals(
        Request $request,
        int $organisation,
        TenantContextManager $ctxMgr,
        PeriodManagementService $periods,
        JournalPostingService $posting
    ): JsonResponse {
        $ctx = $ctxMgr->require();

        $validated = $request->validate([
            'financial_year_name' => ['required', 'string', 'max:50'],
            'financial_year_start' => ['required', 'date'],
            'financial_year_end' => ['required', 'date', 'after:financial_year_start'],
            'rows' => ['required', 'array', 'min:2', 'max:2000'],
            'rows.*.group_ref' => ['required', 'string', 'max:60'],
            'rows.*.transaction_date' => ['required', 'date'],
            'rows.*.description' => ['nullable', 'string', 'max:255'],
            'rows.*.account_code' => ['required', 'string', 'max:40'],
            'rows.*.debit' => ['nullable', 'numeric', 'min:0'],
            'rows.*.credit' => ['nullable', 'numeric', 'min:0'],
            'rows.*.currency_code' => ['nullable', 'string', 'size:3'],
            'rows.*.exchange_rate' => ['nullable', 'numeric', 'gt:0'],
        ]);

        // 1. Ensure the specified Accounting Year & its periods exist
        $existingFy = DB::table('financial_years')
            ->where('organisation_id', $organisation)
            ->where('start_date', '<=', $validated['financial_year_start'])
            ->where('end_date', '>=', $validated['financial_year_end'])
            ->first();

        if (!$existingFy) {
            $periods->createFinancialYearWithPeriods(
                $ctx,
                trim($validated['financial_year_name']),
                $validated['financial_year_start'],
                $validated['financial_year_end']
            );
        }

        // 2. Map account codes -> account IDs for this organisation
        $accountMap = DB::table('chart_of_accounts')
            ->where('organisation_id', $organisation)
            ->pluck('id', 'code')
            ->all();

        $defaultJournalId = (int) (DB::table('journals')->where('organisation_id', $organisation)->value('id') ?: 1);

        // 3. Group rows by group_ref
        $grouped = [];
        foreach ($validated['rows'] as $idx => $row) {
            $code = trim((string) $row['account_code']);
            if (!isset($accountMap[$code])) {
                return response()->json([
                    'message' => "Row " . ($idx + 1) . ": Account code '{$code}' not found in your Chart of Accounts. Seed or create it first.",
                ], 422);
            }
            $ref = trim((string) $row['group_ref']);
            $grouped[$ref][] = [
                'transaction_date' => $row['transaction_date'],
                'description' => $row['description'] ?? "Excel Import ({$ref})",
                'account_id' => (int) $accountMap[$code],
                'debit_transaction' => (string) ($row['debit'] ?? '0'),
                'credit_transaction' => (string) ($row['credit'] ?? '0'),
                'transaction_currency' => strtoupper((string) ($row['currency_code'] ?? 'NGN')),
                'exchange_rate' => (string) ($row['exchange_rate'] ?? '1'),
            ];
        }

        // 4. Post all grouped journals atomically through the central JournalPostingService
        $postedJournals = DB::transaction(function () use ($grouped, $ctx, $defaultJournalId, $posting, $organisation, $validated): array {
            $results = [];
            foreach ($grouped as $ref => $groupLines) {
                $first = $groupLines[0];
                $idempotencyKey = 'bulk-excel-' . $organisation . '-' . md5($validated['financial_year_name'] . '|' . $ref . '|' . json_encode($groupLines));

                $entry = $posting->post($ctx, [
                    'journal_id' => $defaultJournalId,
                    'posting_date' => $first['transaction_date'],
                    'description' => $first['description'],
                    'reference' => $ref,
                    'idempotency_key' => $idempotencyKey,
                    'lines' => array_map(fn ($l) => [
                        'account_id' => $l['account_id'],
                        'transaction_currency' => $l['transaction_currency'],
                        'exchange_rate' => $l['exchange_rate'],
                        'debit_transaction' => $l['debit_transaction'],
                        'credit_transaction' => $l['credit_transaction'],
                        'description' => $l['description'],
                    ], $groupLines),
                ]);

                $results[] = [
                    'group_ref' => $ref,
                    'journal_number' => $entry->journal_number ?? null,
                    'lines_count' => count($groupLines),
                ];
            }

            return $results;
        });

        return response()->json([
            'message' => 'Successfully imported and posted ' . count($postedJournals) . ' double-entry journal(s) for ' . $validated['financial_year_name'] . '.',
            'data' => [
                'financial_year' => $validated['financial_year_name'],
                'imported_count' => count($postedJournals),
                'journals' => $postedJournals,
            ],
        ], 201);
    }

    public function reverseJournal(Request $request, int $organisation, int $journal, TenantContextManager $ctxMgr, JournalReversalService $reversing): JsonResponse
    {
        $validated = $request->validate([
            'reversal_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key') ?? "rev-{$journal}-".now()->timestamp;
        $rev = $reversing->reverse($ctxMgr->require(), $journal, $validated['reversal_date'], $validated['reason'], $idempotencyKey);

        return response()->json(['data' => $rev], 201);
    }

    public function ledger(Request $request, int $organisation, int $account, GeneralLedgerService $gl): JsonResponse
    {
        return response()->json([
            'data' => $gl->getAccountLedger($organisation, $account, $request->query('from'), $request->query('to')),
        ]);
    }

    public function trialBalance(int $organisation, FinancialReportingService $reports): JsonResponse
    {
        return response()->json(['data' => $reports->trialBalance($organisation)]);
    }

    public function incomeStatement(int $organisation, FinancialReportingService $reports): JsonResponse
    {
        return response()->json(['data' => $reports->incomeStatement($organisation)]);
    }

    public function balanceSheet(int $organisation, FinancialReportingService $reports): JsonResponse
    {
        return response()->json(['data' => $reports->balanceSheet($organisation)]);
    }

    public function exportReport(Request $request, int $organisation, string $report, ReportExportService $exporter): Response|JsonResponse
    {
        if (!in_array($report, ['trial-balance', 'income-statement', 'balance-sheet'], true)) {
            return response()->json(['message' => 'Unsupported report type. Allowed: trial-balance, income-statement, balance-sheet.'], 422);
        }

        $format = strtolower((string) $request->query('format', 'csv'));
        if ($format === 'pdf') {
            $html = $exporter->renderStatutoryPdfHtml($organisation, $report);

            return response($html, 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
            ]);
        }

        $csv = $exporter->exportCsv($organisation, $report);
        $filename = "hams-{$report}-org{$organisation}.csv";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
