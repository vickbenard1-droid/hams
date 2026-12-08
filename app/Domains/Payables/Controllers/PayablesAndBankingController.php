<?php

declare(strict_types=1);

namespace App\Domains\Payables\Controllers;

use App\Domains\Banking\Services\BankingReconciliationService;
use App\Domains\Payables\Services\AccountsPayableService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PayablesAndBankingController extends Controller
{
    public function storeSupplier(Request $request, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:200'],
            'payable_account_id' => ['required', 'integer'],
        ]);

        $id = DB::table('suppliers')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $ctx->organisationId,
            'code' => $v['code'],
            'name' => $v['name'],
            'payable_account_id' => $v['payable_account_id'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => DB::table('suppliers')->find($id)], 201);
    }

    public function storeBill(Request $request, TenantContextManager $ctxMgr, AccountsPayableService $ap): JsonResponse
    {
        return response()->json(['data' => $ap->createAndPostBill($ctxMgr->require(), $request->all())], 201);
    }

    public function payBill(Request $request, TenantContextManager $ctxMgr, AccountsPayableService $ap): JsonResponse
    {
        return response()->json(['data' => $ap->paySupplierBill($ctxMgr->require(), $request->all())], 201);
    }

    public function storeBankAccount(Request $request, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $v = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'account_name' => ['required', 'string', 'max:200'],
            'bank_name' => ['required', 'string', 'max:150'],
            'account_number' => ['required', 'string', 'max:40'],
            'gl_account_id' => ['required', 'integer'],
        ]);

        $id = DB::table('bank_accounts')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $ctx->organisationId,
            'code' => $v['code'],
            'account_name' => $v['account_name'],
            'bank_name' => $v['bank_name'],
            'account_number_encrypted' => Crypt::encryptString($v['account_number']),
            'currency_code' => 'NGN',
            'gl_account_id' => $v['gl_account_id'],
            'account_type' => 'bank',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => DB::table('bank_accounts')->find($id)], 201);
    }

    public function reconcile(Request $request, TenantContextManager $ctxMgr, BankingReconciliationService $banking): JsonResponse
    {
        $v = $request->validate([
            'bank_account_id' => ['required', 'integer'],
            'statement_date' => ['required', 'date'],
            'statement_ending_balance' => ['required', 'numeric'],
            'finalise' => ['sometimes', 'boolean'],
        ]);

        $rec = $banking->reconcile(
            $ctxMgr->require(),
            (int) $v['bank_account_id'],
            $v['statement_date'],
            (string) $v['statement_ending_balance'],
            (bool) ($v['finalise'] ?? false)
        );

        return response()->json(['data' => $rec], 201);
    }
}
