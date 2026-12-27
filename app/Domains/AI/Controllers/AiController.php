<?php

declare(strict_types=1);

namespace App\Domains\AI\Controllers;

use App\Domains\AI\Services\AiAdvisoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AiController
{
    public function __construct(
        private readonly AiAdvisoryService $aiService,
    ) {}

    public function getConfig(Request $request, int $organisation): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        return response()->json([
            'data' => $this->aiService->getConfigurations($organisation),
        ]);
    }

    public function saveConfig(Request $request, int $organisation): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:openai,gemini,deepseek'],
            'model_name' => ['required', 'string', 'max:80'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $org = DB::table('organisations')->where('id', $organisation)->firstOrFail();

        $configs = $this->aiService->saveConfiguration(
            tenantId: (int) $org->tenant_id,
            orgId: $organisation,
            provider: $validated['provider'],
            modelName: $validated['model_name'],
            apiKey: $validated['api_key'] ?? null,
            isActive: (bool) ($validated['is_active'] ?? true),
        );

        return response()->json([
            'message' => strtoupper($validated['provider']) . ' BYOK configuration saved (API key AES-256 encrypted).',
            'data' => $configs,
        ]);
    }

    public function chat(Request $request, int $organisation): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:4000'],
            'provider' => ['nullable', 'string', 'in:openai,gemini,deepseek'],
        ]);

        $org = DB::table('organisations')->where('id', $organisation)->firstOrFail();

        $result = $this->aiService->askAdvisor(
            tenantId: (int) $org->tenant_id,
            orgId: $organisation,
            prompt: $validated['prompt'],
            preferredProvider: $validated['provider'] ?? null,
        );

        return response()->json(['data' => $result]);
    }

    public function ocr(Request $request, int $organisation): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'raw_text' => ['nullable', 'string', 'max:15000'],
            'image_base64' => ['nullable', 'string'],
            'mime_type' => ['nullable', 'string', 'max:60'],
            'provider' => ['nullable', 'string', 'in:openai,gemini,deepseek'],
        ]);

        $org = DB::table('organisations')->where('id', $organisation)->firstOrFail();

        $result = $this->aiService->extractReceiptOcr(
            tenantId: (int) $org->tenant_id,
            orgId: $organisation,
            rawText: $validated['raw_text'] ?? null,
            imageBase64: $validated['image_base64'] ?? null,
            mimeType: $validated['mime_type'] ?? null,
            preferredProvider: $validated['provider'] ?? null,
        );

        return response()->json(['data' => $result]);
    }

    public function listSuggestions(Request $request, int $organisation): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        return response()->json([
            'data' => $this->aiService->listSuggestions($organisation),
        ]);
    }

    public function updateSuggestion(Request $request, int $organisation, int $suggestion): JsonResponse
    {
        if ($denied = $this->denyIfStarterPlan($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:accepted_as_draft,dismissed'],
        ]);

        $result = $this->aiService->updateSuggestionStatus($organisation, $suggestion, $validated['status']);

        return response()->json(['data' => $result]);
    }

    public function getAdminAiSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        return response()->json([
            'data' => $this->aiService->getPlatformSettings(),
        ]);
    }

    public function saveAdminAiSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $validated = $request->validate([
            'openai_model' => ['nullable', 'string', 'max:80'],
            'openai_api_key' => ['nullable', 'string', 'max:500'],
            'gemini_model' => ['nullable', 'string', 'max:80'],
            'gemini_api_key' => ['nullable', 'string', 'max:500'],
            'deepseek_model' => ['nullable', 'string', 'max:80'],
            'deepseek_api_key' => ['nullable', 'string', 'max:500'],
        ]);

        $settings = $this->aiService->savePlatformSettings($validated);

        return response()->json([
            'message' => 'Platform AI credentials saved securely (AES-256 encrypted in database).',
            'data' => $settings,
        ]);
    }

    public function askSonia(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:1000'],
        ]);

        $q = strtolower(trim($validated['question']));

        $answer = match (true) {
            str_contains($q, 'subscrib') || str_contains($q, 'plan') || str_contains($q, 'pay') || str_contains($q, 'price') || str_contains($q, 'upgrade') =>
                "To view plans and subscribe:\n1. Click 'Subscription & Billing' in the left sidebar under Practice & Platform.\n2. Compare Starter, Professional, and Enterprise tiers.\n3. Click 'Pay with Paystack' or 'Pay with Stripe' (or contact the Super Admin for Cash / Bank Transfer activation).",

            str_contains($q, 'invoice') || str_contains($q, 'customer') || str_contains($q, 'whatsapp') || str_contains($q, 'vat') =>
                "To create and send a Sales Invoice:\n1. Open 'Sales & Receivables' under Operations in the sidebar.\n2. Add a Customer first, then fill in the invoice details (click 'Auto-Calc 7.5% VAT' if applicable) and click 'Post Sales Invoice to GL'.\n3. In the Posted Sales Invoices table below, click 'Email' or 'WhatsApp' to deliver it directly to your customer.",

            str_contains($q, 'journal') || str_contains($q, 'debit') || str_contains($q, 'credit') || str_contains($q, 'post') =>
                "To post a Double-Entry Journal:\n1. Click 'Journal Entry Grid' under Core Accounting.\n2. Add debit and credit lines (Total Debits must equal Total Credits in your functional currency).\n3. Click 'Post Journal' — posted journals are immutable and immediately update your General Ledger and Trial Balance.",

            str_contains($q, 'report') || str_contains($q, 'pdf') || str_contains($q, 'csv') || str_contains($q, 'excel') || str_contains($q, 'balance sheet') || str_contains($q, 'trial balance') =>
                "To view and export Financial Reports:\n1. Click 'Financial Reports' under Core Accounting.\n2. Use the export buttons at the top right for Trial Balance, P&L (Income Statement), or Balance Sheet in either CSV/Excel or Statutory PDF format.",

            str_contains($q, 'organisation') || str_contains($q, 'organization') || str_contains($q, 'company') || str_contains($q, 'coa') || str_contains($q, 'chart of account') =>
                "To create an Organisation and Chart of Accounts:\n1. Enter your business name in the 'New Organisation...' box in the top bar and click '+ Add'.\n2. Your Nigeria/IFRS Chart of Accounts is seeded automatically, or you can open 'Chart of Accounts' in the sidebar and click 'Seed Nigeria/IFRS Template'.",

            str_contains($q, 'bill') || str_contains($q, 'supplier') || str_contains($q, 'payable') =>
                "To manage Suppliers & Bills:\n1. Click 'Purchases & Payables' under Operations in the sidebar.\n2. Add your supplier, record the supplier bill, and post it directly to Accounts Payable & Expense/Asset accounts.",

            str_contains($q, 'bank') || str_contains($q, 'reconcil') =>
                "To reconcile Bank Accounts:\n1. Open 'Banking & Reconciliation' under Operations in the sidebar.\n2. Add your bank account linked to a GL bank code and run zero-difference bank reconciliations.",

            str_contains($q, 'ai') || str_contains($q, 'ocr') || str_contains($q, 'receipt') =>
                "To use the AI Financial Advisor & Receipt OCR (Professional & Enterprise plans):\n1. Click 'AI Advisor & OCR' under Practice & Platform.\n2. Ask questions about your live ledger, upload a receipt image for OCR extraction, or enter your own OpenAI, Google Gemini, or DeepSeek API key.",

            str_contains($q, 'dark') || str_contains($q, 'light') || str_contains($q, 'theme') =>
                "You can switch between Light and Dark mode anytime using the '🌙 Dark / ☀️ Light' button in the top-right header bar.",

            str_contains($q, 'password') || str_contains($q, 'forgot') || str_contains($q, 'google') =>
                "On the Sign In screen, you can click 'Forgot password?' to receive a reset link by email, or click 'Sign in with Google' to log in with your Google account.",

            default =>
                "Here's a quick map of HAMS Enterprise:\n• Core Accounting: Executive Dashboard, Chart of Accounts, Journal Entry Grid, General Ledger, Financial Reports (CSV/PDF).\n• Operations: Sales & Receivables, Purchases & Payables, Banking, Inventory (FIFO), Fixed Assets, Payroll & Tax.\n• Practice & Platform: AI Advisor & OCR, Subscription & Billing, Accounting Firm Portal.\n\nAsk me about any specific screen (for example: 'How do I create an invoice?' or 'How do I export PDF reports?').",
        };

        return response()->json([
            'data' => [
                'assistant' => 'Sonia',
                'answer' => $answer,
            ],
        ]);
    }

    private function denyIfStarterPlan(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($user === null || $user->is_super_admin) {
            return null;
        }

        $planCode = DB::table('subscriptions as s')
            ->join('subscription_plans as sp', 'sp.id', '=', 's.plan_id')
            ->where('s.tenant_id', $user->primary_tenant_id)
            ->whereIn('s.status', ['active', 'trialing'])
            ->value('sp.code');

        if ($planCode !== null && str_starts_with(strtolower((string) $planCode), 'starter')) {
            return response()->json([
                'error' => [
                    'code' => 'PLAN_UPGRADE_REQUIRED',
                    'message' => 'AI Advisor & Receipt OCR is not available on the Starter plan. Please upgrade to Professional or Enterprise.',
                ],
            ], 403);
        }

        return null;
    }
}
