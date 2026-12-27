<?php

declare(strict_types=1);

namespace App\Domains\Consolidation\Controllers;

use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TaxBudgetConsolidationController extends Controller
{
    public function taxSummary(int $organisation): JsonResponse
    {
        $rules = DB::table('tax_rules')
            ->where(function ($q) use ($organisation): void {
                $q->whereNull('organisation_id')->orWhere('organisation_id', $organisation);
            })
            ->orderBy('jurisdiction_code')
            ->limit(25)
            ->get();

        $taxAccounts = DB::table('chart_of_accounts as coa')
            ->leftJoin('account_balances as ab', function ($join) use ($organisation): void {
                $join->on('ab.account_id', '=', 'coa.id')->where('ab.organisation_id', '=', $organisation);
            })
            ->where('coa.organisation_id', $organisation)
            ->whereIn('coa.code', ['2100', '2110', '2120', '2200', '1150'])
            ->select(
                'coa.code',
                'coa.name',
                DB::raw('COALESCE(SUM(ab.debit_total), 0) as total_debit'),
                DB::raw('COALESCE(SUM(ab.credit_total), 0) as total_credit')
            )
            ->groupBy('coa.code', 'coa.name')
            ->get();

        return response()->json([
            'data' => [
                'tax_rules' => $rules,
                'tax_accounts' => $taxAccounts,
            ],
        ]);
    }

    public function listBudgets(int $organisation): JsonResponse
    {
        return response()->json([
            'data' => DB::table('budgets')->where('organisation_id', $organisation)->orderByDesc('id')->get(),
        ]);
    }

    public function storeBudget(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'budget_type' => ['sometimes', 'string', 'in:annual,monthly,department,project'],
            'total_amount' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $fyId = DB::table('financial_years')->where('organisation_id', $organisation)->orderByDesc('id')->value('id');
        if (!$fyId) {
            return response()->json(['message' => 'Create a Financial Year first before creating a budget.'], 422);
        }

        $id = DB::table('budgets')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $organisation,
            'financial_year_id' => $fyId,
            'name' => trim($v['name']),
            'budget_type' => $v['budget_type'] ?? 'annual',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => "Budget '{$v['name']}' created.", 'data' => DB::table('budgets')->find($id)], 201);
    }

    public function listConsolidation(int $organisation): JsonResponse
    {
        return response()->json([
            'data' => [
                'groups' => DB::table('consolidation_groups')->where('organisation_id', $organisation)->orderByDesc('id')->get(),
                'runs' => DB::table('consolidation_runs')->where('organisation_id', $organisation)->orderByDesc('id')->limit(20)->get(),
            ],
        ]);
    }

    public function storeConsolidationGroup(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'presentation_currency' => ['sometimes', 'string', 'size:3'],
        ]);

        $id = DB::table('consolidation_groups')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $organisation,
            'name' => trim($v['name']),
            'presentation_currency' => strtoupper($v['presentation_currency'] ?? 'NGN'),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => "Consolidation Group '{$v['name']}' created.", 'data' => DB::table('consolidation_groups')->find($id)], 201);
    }
}
