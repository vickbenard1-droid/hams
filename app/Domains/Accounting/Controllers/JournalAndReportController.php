<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Controllers;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\GeneralLedgerService;
use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\JournalReversalService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class JournalAndReportController extends Controller
{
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
}
