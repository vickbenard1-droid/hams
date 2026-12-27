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
