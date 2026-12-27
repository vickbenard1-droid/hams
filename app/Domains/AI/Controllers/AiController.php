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
            str_contains($q, 'firm') || str_contains($q, 'delegat') || str_contains($q, 'cross-tenant') || str_contains($q, 'accountant') || str_contains($q, 'client') =>
                "How the Accounting Firm & Cross-Tenant Client Delegation Portal works:\n1. Zero Implicit Access: An accounting firm can never see a client's books without explicit approval.\n2. Share Organisation UUID: The client opens 'Accounting Firm Portal' (under Practice & Platform) and copies their Organisation Share ID (UUID).\n3. Firm Requests Access: The firm registers under '1. Register Accounting Firm', adds staff (Partner/Manager/Associate/Auditor) under '2. Invite Firm Staff', and enters the client's UUID under '3. Request Client Access'.\n4. Approve or Revoke Anytime: The client sees the request under 'Incoming Accounting Firm Requests' and clicks 'Accept & Grant Access' (time-bound & logged) or 'Revoke' to cut off access immediately.",

            str_contains($q, 'super admin') || str_contains($q, 'superadmin') || str_contains($q, 'smtp') || str_contains($q, 'branding') || str_contains($q, 'logo') || str_contains($q, 'saas') || str_contains($q, 'standalone') || str_contains($q, 'manual') || str_contains($q, 'cash') || str_contains($q, 'transfer') =>
                "Inside the SUPER ADMIN CONSOLE (visible only to the platform owner):\n• Platform Overview & Users: View registered individuals, organisations, subscribed vs. unsubscribed counts, and switch between SAAS and STANDALONE mode with one click.\n• Payment Gateways: Enter Paystack & Stripe keys (AES-256 encrypted).\n• AI Provider Keys: Enter platform default OpenAI, Google Gemini & DeepSeek keys.\n• Email / SMTP Mailer: Configure Gmail or domain SMTP so Welcome, Reset, and Invoice emails send automatically.\n• White-Label Branding: Upload a logo from your computer, set brand name/colors, and configure Google OAuth Sign-In.\n• SaaS Plans & Activation: Edit plan prices live or mark a user/organisation paid via Cash or Bank Transfer.",

            str_contains($q, 'subscrib') || str_contains($q, 'plan') || str_contains($q, 'pay') || str_contains($q, 'price') || str_contains($q, 'upgrade') || str_contains($q, 'starter') =>
                "To view plans and subscribe:\n1. Click 'Subscription & Billing' in the left sidebar under Practice & Platform.\n2. Compare Starter (core accounting), Professional, and Enterprise tiers (AI Advisor & OCR requires Professional or Enterprise).\n3. Click 'Pay with Paystack' or 'Pay with Stripe', or contact the Super Admin to activate your account after a Cash / Bank Transfer payment.",

            str_contains($q, 'invoice') || str_contains($q, 'customer') || str_contains($q, 'whatsapp') || str_contains($q, 'vat') || str_contains($q, 'receivable') =>
                "To create and deliver a Sales Invoice:\n1. Open 'Sales & Receivables' under Operations in the sidebar.\n2. Add a Customer first, then fill in the invoice line (click 'Auto-Calc 7.5% VAT' for Nigerian VAT) and click 'Post Sales Invoice to GL'.\n3. In the Posted Sales Invoices table below, click 'Email' or 'WhatsApp' to deliver the invoice directly to your customer.",

            str_contains($q, 'journal') || str_contains($q, 'debit') || str_contains($q, 'credit') || str_contains($q, 'ledger') || str_contains($q, 'post') =>
                "To post Double-Entry Journals & view the General Ledger:\n1. Open 'Journal Entry Grid' under Core Accounting.\n2. Enter balanced debit and credit lines (Total Debits must equal Total Credits in your functional currency) and click 'Post Journal'.\n3. Posted journals are immutable (corrections use controlled reversals) and appear immediately in 'General Ledger' and 'Financial Reports'.",

            str_contains($q, 'report') || str_contains($q, 'pdf') || str_contains($q, 'csv') || str_contains($q, 'excel') || str_contains($q, 'balance sheet') || str_contains($q, 'trial balance') || str_contains($q, 'profit') =>
                "To view and export IFRS Financial Reports:\n1. Open 'Financial Reports' under Core Accounting.\n2. Use the export buttons at the top right to download Trial Balance, Income Statement (P&L), or Balance Sheet as Excel-ready CSV or print-ready Statutory PDF.",

            str_contains($q, 'organisation') || str_contains($q, 'organization') || str_contains($q, 'company') || str_contains($q, 'coa') || str_contains($q, 'chart of account') =>
                "To create an Organisation and Chart of Accounts:\n1. Enter your business name in the 'New Organisation...' box in the top bar and click '+ Add' (or use the setup card on any module).\n2. Your Nigeria/IFRS Chart of Accounts is seeded automatically, or open 'Chart of Accounts' and click 'Seed Nigeria/IFRS Template'.",

            str_contains($q, 'bill') || str_contains($q, 'supplier') || str_contains($q, 'payable') =>
                "To manage Suppliers & Bills:\n1. Open 'Purchases & Payables' under Operations in the sidebar.\n2. Add a supplier, enter the supplier bill (including Input VAT / WHT where applicable), and post directly to Accounts Payable.",

            str_contains($q, 'bank') || str_contains($q, 'reconcil') =>
                "To manage Banking & Reconciliation:\n1. Open 'Banking & Reconciliation' under Operations.\n2. Link a bank account to its GL bank code and run zero-difference bank reconciliations against your statement balance.",

            str_contains($q, 'inventory') || str_contains($q, 'fifo') || str_contains($q, 'asset') || str_contains($q, 'depreciation') || str_contains($q, 'payroll') || str_contains($q, 'tax') =>
                "Under Operations in the sidebar you have:\n• Inventory (FIFO): Track stock movements, FIFO cost layers, and COGS.\n• Fixed Assets: Manage asset register, IAS 16 depreciation, and tax capital allowances.\n• Payroll & Tax: Process employee salaries, PAYE, pension, and statutory tax schedules.",

            str_contains($q, 'ai') || str_contains($q, 'ocr') || str_contains($q, 'receipt') || str_contains($q, 'openai') || str_contains($q, 'gemini') || str_contains($q, 'deepseek') =>
                "To use the AI Financial Advisor & Receipt OCR (Professional & Enterprise plans):\n1. Open 'AI Advisor & OCR' under Practice & Platform.\n2. Ask questions about your live Trial Balance/P&L, upload receipt/invoice images for OCR extraction, or enter your own OpenAI, Google Gemini, or DeepSeek API key (strictly advisory — AI never posts journals automatically).",

            str_contains($q, 'dark') || str_contains($q, 'light') || str_contains($q, 'theme') || str_contains($q, 'mobile') || str_contains($q, 'pwa') || str_contains($q, 'offline') || str_contains($q, 'install') =>
                "Interface & Mobile App tips:\n• Light / Dark Mode: Click '🌙 Dark / ☀️ Light' in the top-right header.\n• Mobile Navigation: Tap the menu (☰) button in the top-left corner on phones/tablets.\n• Install PWA App: Use the post-registration install popup or your browser's 'Add to Home Screen' / Install icon for offline shell access.",

            str_contains($q, 'password') || str_contains($q, 'forgot') || str_contains($q, 'reset') || str_contains($q, 'google') || str_contains($q, 'login') =>
                "Account & Sign-In help:\n• Forgot Password: Click 'Forgot password?' on the Sign In screen to receive a 60-minute reset link by email.\n• Google Sign-In: Click 'Sign in with Google' or 'Sign up with Google' on the login screen.",

            default =>
                "Here's everything you can ask me about in HAMS Enterprise:\n• Core Accounting: Executive Dashboard (ApexCharts), Chart of Accounts, Journal Entry Grid, General Ledger, Financial Reports (CSV/PDF).\n• Operations: Sales & Receivables (Email/WhatsApp), Purchases & Payables, Banking, Inventory (FIFO), Fixed Assets, Payroll & Tax.\n• Practice & Platform: AI Advisor & OCR, Subscription & Billing, Accounting Firm & Client Delegation Portal.\n• Settings: Light/Dark Mode, PWA Mobile App, Google Sign-In, and Forgot Password.\n\nAsk me about any of these!",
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
