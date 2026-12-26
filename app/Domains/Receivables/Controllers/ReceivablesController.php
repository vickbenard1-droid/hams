<?php

declare(strict_types=1);

namespace App\Domains\Receivables\Controllers;

use App\Domains\Receivables\Services\AccountsReceivableService;
use App\Domains\Receivables\Services\InvoiceDeliveryService;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ReceivablesController extends Controller
{
    public function listCustomers(TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();

        return response()->json([
            'data' => DB::table('customers')->where('organisation_id', $ctx->organisationId)->orderBy('code')->get(),
        ]);
    }

    public function storeCustomer(Request $request, TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:200'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'receivable_account_id' => ['required', 'integer'],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0'],
        ]);

        $id = DB::table('customers')->insertGetId([
            'tenant_id' => $ctx->tenantId,
            'organisation_id' => $ctx->organisationId,
            'code' => $validated['code'],
            'name' => $validated['name'],
            'currency_code' => strtoupper($validated['currency_code'] ?? 'NGN'),
            'receivable_account_id' => $validated['receivable_account_id'],
            'payment_terms_days' => $validated['payment_terms_days'] ?? 30,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => DB::table('customers')->find($id)], 201);
    }

    public function listInvoices(TenantContextManager $ctxMgr): JsonResponse
    {
        $ctx = $ctxMgr->require();

        $invoices = DB::table('sales_invoices')
            ->leftJoin('customers', 'customers.id', '=', 'sales_invoices.customer_id')
            ->where('sales_invoices.organisation_id', $ctx->organisationId)
            ->select('sales_invoices.*', 'customers.name as customer_name')
            ->orderByDesc('sales_invoices.id')
            ->limit(50)
            ->get();

        return response()->json(['data' => $invoices]);
    }

    public function storeInvoice(Request $request, TenantContextManager $ctxMgr, AccountsReceivableService $ar): JsonResponse
    {
        $invoice = $ar->createAndPostInvoice($ctxMgr->require(), $request->all());

        return response()->json(['data' => $invoice], 201);
    }

    public function deliverInvoice(Request $request, int $organisation, int $invoice, InvoiceDeliveryService $delivery): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:email,whatsapp'],
            'recipient' => ['required', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $delivery->deliver(
            orgId: $organisation,
            invoiceId: $invoice,
            channel: $validated['channel'],
            recipient: $validated['recipient'],
            customMessage: $validated['message'] ?? null,
        );

        return response()->json(['data' => $result]);
    }

    public function storeReceipt(Request $request, TenantContextManager $ctxMgr, AccountsReceivableService $ar): JsonResponse
    {
        $receipt = $ar->postReceiptAndAllocate($ctxMgr->require(), $request->all());

        return response()->json(['data' => $receipt], 201);
    }
}
