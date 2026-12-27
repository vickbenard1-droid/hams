<?php

declare(strict_types=1);

namespace App\Domains\Inventory\Controllers;

use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OperationsController extends Controller
{
    public function listInventory(int $organisation): JsonResponse
    {
        return response()->json([
            'data' => [
                'products' => DB::table('products')->where('organisation_id', $organisation)->orderByDesc('id')->get(),
                'warehouses' => DB::table('warehouses')->where('organisation_id', $organisation)->get(),
            ],
        ]);
    }

    public function storeProduct(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'sku' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:200'],
            'product_type' => ['sometimes', 'string', 'in:inventory,non_inventory,service'],
            'weighted_avg_cost' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $catId = DB::table('product_categories')->where('organisation_id', $organisation)->value('id');
        if (!$catId) {
            $catId = DB::table('product_categories')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $organisation,
                'code' => 'GEN',
                'name' => 'General Inventory',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (!DB::table('warehouses')->where('organisation_id', $organisation)->exists()) {
            DB::table('warehouses')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $organisation,
                'code' => 'MAIN',
                'name' => 'Main Warehouse',
                'branch_id' => 0,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $invAccId = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '1200')->value('id');
        $cogsAccId = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '5000')->value('id');
        $revAccId = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '4000')->value('id')
            ?? DB::table('chart_of_accounts')->where('organisation_id', $organisation)->value('id')
            ?? 1;

        $id = DB::table('products')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $organisation,
            'category_id' => $catId,
            'sku' => strtoupper(trim($v['sku'])),
            'name' => trim($v['name']),
            'product_type' => $v['product_type'] ?? 'inventory',
            'inventory_account_id' => $invAccId,
            'cogs_account_id' => $cogsAccId,
            'revenue_account_id' => $revAccId,
            'weighted_avg_cost' => number_format((float) ($v['weighted_avg_cost'] ?? 0), 4, '.', ''),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Product added to Inventory.', 'data' => DB::table('products')->find($id)], 201);
    }

    public function listAssets(int $organisation): JsonResponse
    {
        return response()->json([
            'data' => [
                'assets' => DB::table('fixed_assets')->where('organisation_id', $organisation)->orderByDesc('id')->get(),
            ],
        ]);
    }

    public function storeAsset(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'asset_code' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:200'],
            'acquisition_date' => ['required', 'date'],
            'acquisition_cost' => ['required', 'numeric', 'min:0.01'],
            'residual_value' => ['sometimes', 'numeric', 'min:0'],
            'useful_life_months' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'depreciation_method' => ['sometimes', 'string', 'in:straight_line,reducing_balance'],
        ]);

        $catId = DB::table('asset_categories')->where('organisation_id', $organisation)->value('id');
        if (!$catId) {
            $ppeAcc = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '1500')->value('id') ?? 1;
            $accDep = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '1590')->value('id') ?? $ppeAcc;
            $depExp = DB::table('chart_of_accounts')->where('organisation_id', $organisation)->where('code', '5300')->value('id') ?? $ppeAcc;
            $catId = DB::table('asset_categories')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $organisation,
                'code' => 'PPE',
                'name' => 'Property, Plant & Equipment',
                'asset_account_id' => $ppeAcc,
                'accum_dep_account_id' => $accDep,
                'dep_expense_account_id' => $depExp,
                'default_useful_life_months' => 60,
                'default_method' => 'straight_line',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $id = DB::table('fixed_assets')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $organisation,
            'category_id' => $catId,
            'asset_code' => strtoupper(trim($v['asset_code'])),
            'name' => trim($v['name']),
            'acquisition_date' => $v['acquisition_date'],
            'acquisition_cost' => number_format((float) $v['acquisition_cost'], 4, '.', ''),
            'residual_value' => number_format((float) ($v['residual_value'] ?? 0), 4, '.', ''),
            'useful_life_months' => (int) ($v['useful_life_months'] ?? 60),
            'depreciation_method' => $v['depreciation_method'] ?? 'straight_line',
            'accumulated_depreciation' => '0.0000',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Fixed Asset registered.', 'data' => DB::table('fixed_assets')->find($id)], 201);
    }

    public function listPayroll(int $organisation): JsonResponse
    {
        return response()->json([
            'data' => [
                'employees' => DB::table('employees')->where('organisation_id', $organisation)->orderByDesc('id')->get(),
                'payroll_runs' => DB::table('payroll_runs')->where('organisation_id', $organisation)->orderByDesc('id')->limit(20)->get(),
            ],
        ]);
    }

    public function storeEmployee(Request $request, int $organisation, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'employee_code' => ['required', 'string', 'max:40'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'monthly_gross' => ['required', 'numeric', 'min:0'],
            'monthly_pensionable_bht' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $gross = (float) $v['monthly_gross'];
        $bht = isset($v['monthly_pensionable_bht']) ? (float) $v['monthly_pensionable_bht'] : round($gross * 0.75, 2);

        $id = DB::table('employees')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $organisation,
            'employee_code' => strtoupper(trim($v['employee_code'])),
            'first_name' => trim($v['first_name']),
            'last_name' => trim($v['last_name']),
            'email' => strtolower(trim($v['email'])),
            'monthly_gross' => number_format($gross, 4, '.', ''),
            'monthly_pensionable_bht' => number_format($bht, 4, '.', ''),
            'annual_rent_declared' => '0.0000',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['message' => 'Employee added to Payroll.', 'data' => DB::table('employees')->find($id)], 201);
    }
}
