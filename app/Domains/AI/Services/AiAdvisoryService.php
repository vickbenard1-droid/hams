<?php

declare(strict_types=1);

namespace App\Domains\AI\Services;

use App\Domains\Accounting\Services\FinancialReportingService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class AiAdvisoryService
{
    public function __construct(
        private readonly FinancialReportingService $reportingService,
    ) {}

    public function getConfigurations(int $orgId): array
    {
        $rows = DB::table('ai_configurations')
            ->where('organisation_id', $orgId)
            ->get()
            ->keyBy('provider');

        $defaults = [
            'openai' => 'gpt-4o-mini',
            'gemini' => 'gemini-2.0-flash',
            'deepseek' => 'deepseek-chat',
        ];

        $result = [];
        foreach (['openai', 'gemini'] as $provider) {
            $row = $rows->get($provider);
            $result[$provider] = [
                'provider' => $provider,
                'model_name' => $row->model_name ?? $defaults[$provider],
                'is_active' => $row ? (bool) $row->is_active : false,
                'key_configured' => $row !== null && !empty($row->api_key_encrypted),
                'updated_at' => $row->updated_at ?? null,
            ];
        }

        $dsKey = DB::table('system_settings')->where('setting_key', "org.{$orgId}.ai.deepseek_api_key")->first();
        $dsModel = DB::table('system_settings')->where('setting_key', "org.{$orgId}.ai.deepseek_model")->first();
        $result['deepseek'] = [
            'provider' => 'deepseek',
            'model_name' => $dsModel->setting_value ?? $defaults['deepseek'],
            'is_active' => $dsKey !== null && !empty($dsKey->setting_value),
            'key_configured' => $dsKey !== null && !empty($dsKey->setting_value),
            'updated_at' => $dsKey->updated_at ?? null,
        ];

        return $result;
    }

    public function saveConfiguration(
        int $tenantId,
        int $orgId,
        string $provider,
        string $modelName,
        ?string $apiKey,
        bool $isActive = true
    ): array {
        if (!in_array($provider, ['openai', 'gemini', 'deepseek'], true)) {
            throw new RuntimeException('Unsupported AI provider. Allowed: openai, gemini, deepseek.');
        }

        if ($provider === 'deepseek') {
            $existing = DB::table('system_settings')->where('setting_key', "org.{$orgId}.ai.deepseek_api_key")->first();
            $encryptedKey = $existing->setting_value ?? '';
            if ($apiKey !== null && trim($apiKey) !== '') {
                $encryptedKey = Crypt::encryptString(trim($apiKey));
            }
            if ($encryptedKey === '') {
                throw new RuntimeException('An API key is required when configuring deepseek for the first time.');
            }
            DB::table('system_settings')->updateOrInsert(
                ['setting_key' => "org.{$orgId}.ai.deepseek_api_key"],
                ['setting_value' => $encryptedKey, 'is_encrypted' => true, 'updated_at' => now(), 'created_at' => now()]
            );
            DB::table('system_settings')->updateOrInsert(
                ['setting_key' => "org.{$orgId}.ai.deepseek_model"],
                ['setting_value' => trim($modelName), 'is_encrypted' => false, 'updated_at' => now(), 'created_at' => now()]
            );

            return $this->getConfigurations($orgId);
        }

        $existing = DB::table('ai_configurations')
            ->where('organisation_id', $orgId)
            ->where('provider', $provider)
            ->first();

        $encryptedKey = $existing->api_key_encrypted ?? '';
        if ($apiKey !== null && trim($apiKey) !== '') {
            $encryptedKey = Crypt::encryptString(trim($apiKey));
        }

        if ($encryptedKey === '') {
            throw new RuntimeException("An API key is required when configuring {$provider} for the first time.");
        }

        DB::table('ai_configurations')->updateOrInsert(
            ['organisation_id' => $orgId, 'provider' => $provider],
            [
                'tenant_id' => $tenantId,
                'model_name' => trim($modelName),
                'api_key_encrypted' => $encryptedKey,
                'is_active' => $isActive,
                'updated_at' => now(),
                'created_at' => $existing->created_at ?? now(),
            ]
        );

        return $this->getConfigurations($orgId);
    }

    public function askAdvisor(int $tenantId, int $orgId, string $prompt, ?string $preferredProvider = null): array
    {
        $config = $this->resolveActiveConfig($orgId, $preferredProvider);
        $apiKey = Crypt::decryptString($config->api_key_encrypted);

        $context = $this->buildFinancialContext($orgId);
        $systemPrompt = "You are HAMS AI Financial Advisor, a Chartered Accountant & IFRS assistant for the Hybrid Accounting Management System. "
            . "STRICT GOVERNANCE RULE: You are strictly advisory. You MUST NEVER claim to post journals, approve payments, or modify financial records. "
            . "Always recommend human accountant review. Base your analysis on the organisation's live ledger snapshot below:\n"
            . json_encode($context, JSON_PRETTY_PRINT);

        $answer = match ($config->provider) {
            'openai' => $this->callOpenAi($apiKey, $config->model_name, $systemPrompt, $prompt),
            'deepseek' => $this->callDeepSeek($apiKey, $config->model_name, $systemPrompt, $prompt),
            default => $this->callGemini($apiKey, $config->model_name, $systemPrompt, $prompt),
        };

        $payload = [
            'provider' => $config->provider,
            'model' => $config->model_name,
            'question' => $prompt,
            'answer' => $answer,
            'advisory_only' => true,
        ];

        $suggestionId = DB::table('ai_suggestions')->insertGetId([
            'tenant_id' => $tenantId,
            'organisation_id' => $orgId,
            'suggestion_type' => 'variance_summary',
            'payload' => json_encode($payload),
            'ai_generated' => true,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'suggestion_id' => $suggestionId,
            'provider' => $config->provider,
            'model' => $config->model_name,
            'answer' => $answer,
            'advisory_only' => true,
        ];
    }

    public function extractReceiptOcr(
        int $tenantId,
        int $orgId,
        ?string $rawText = null,
        ?string $imageBase64 = null,
        ?string $mimeType = null,
        ?string $preferredProvider = null
    ): array {
        if (empty($rawText) && empty($imageBase64)) {
            throw new RuntimeException('Provide either receipt/invoice text or a base64-encoded image for OCR extraction.');
        }

        $config = $this->resolveActiveConfig($orgId, $preferredProvider);
        $apiKey = Crypt::decryptString($config->api_key_encrypted);

        $accounts = DB::table('chart_of_accounts')
            ->where('organisation_id', $orgId)
            ->whereIn('account_type', ['expense', 'asset'])
            ->select('code', 'name', 'account_type')
            ->limit(40)
            ->get()
            ->toArray();

        $systemPrompt = "You are HAMS Receipt & Invoice OCR Extractor. Extract structured accounting data from the provided receipt/invoice. "
            . "Return ONLY valid JSON with keys: vendor_name, invoice_number, invoice_date (YYYY-MM-DD), currency (3-letter ISO), "
            . "subtotal (string decimal), vat_amount (string decimal), total_amount (string decimal), suggested_account_code, suggested_description, confidence_notes. "
            . "Available organisation accounts: " . json_encode($accounts);

        $userPrompt = $rawText
            ? "Extract structured invoice/receipt JSON from this text:\n{$rawText}"
            : "Extract structured invoice/receipt JSON from the attached receipt/invoice image.";

        $rawResponse = match ($config->provider) {
            'openai' => $this->callOpenAi($apiKey, $config->model_name, $systemPrompt, $userPrompt, $imageBase64, $mimeType),
            'deepseek' => $this->callDeepSeek($apiKey, $config->model_name, $systemPrompt, $userPrompt),
            default => $this->callGemini($apiKey, $config->model_name, $systemPrompt, $userPrompt, $imageBase64, $mimeType),
        };

        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($rawResponse));
        $parsed = json_decode((string) $cleaned, true);
        if (!is_array($parsed)) {
            $parsed = [
                'raw_extraction' => $rawResponse,
                'parse_warning' => 'Model returned non-JSON text; review manually before creating a draft.',
            ];
        }

        $payload = [
            'provider' => $config->provider,
            'model' => $config->model_name,
            'extracted' => $parsed,
            'advisory_only' => true,
        ];

        $suggestionId = DB::table('ai_suggestions')->insertGetId([
            'tenant_id' => $tenantId,
            'organisation_id' => $orgId,
            'suggestion_type' => 'ocr_invoice',
            'payload' => json_encode($payload),
            'ai_generated' => true,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'suggestion_id' => $suggestionId,
            'provider' => $config->provider,
            'model' => $config->model_name,
            'extracted' => $parsed,
            'status' => 'pending',
            'advisory_only' => true,
        ];
    }

    public function listSuggestions(int $orgId): array
    {
        return DB::table('ai_suggestions')
            ->where('organisation_id', $orgId)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(function ($row) {
                $row->payload = json_decode((string) $row->payload, true);
                return $row;
            })
            ->toArray();
    }

    public function updateSuggestionStatus(int $orgId, int $suggestionId, string $status): array
    {
        if (!in_array($status, ['accepted_as_draft', 'dismissed'], true)) {
            throw new RuntimeException('Invalid status. Allowed: accepted_as_draft, dismissed.');
        }

        $updated = DB::table('ai_suggestions')
            ->where('organisation_id', $orgId)
            ->where('id', $suggestionId)
            ->update(['status' => $status, 'updated_at' => now()]);

        if ($updated === 0) {
            throw new RuntimeException('AI suggestion not found for this organisation.');
        }

        return ['id' => $suggestionId, 'status' => $status];
    }

    public function getPlatformSettings(): array
    {
        $rows = DB::table('system_settings')
            ->whereIn('setting_key', [
                'ai.openai_model', 'ai.openai_api_key',
                'ai.gemini_model', 'ai.gemini_api_key',
                'ai.deepseek_model', 'ai.deepseek_api_key',
            ])
            ->get()
            ->keyBy('setting_key');

        return [
            'openai_model' => $rows->get('ai.openai_model')->setting_value ?? 'gpt-4o-mini',
            'openai_key_configured' => $rows->has('ai.openai_api_key') && !empty($rows->get('ai.openai_api_key')->setting_value),
            'gemini_model' => $rows->get('ai.gemini_model')->setting_value ?? 'gemini-2.0-flash',
            'gemini_key_configured' => $rows->has('ai.gemini_api_key') && !empty($rows->get('ai.gemini_api_key')->setting_value),
            'deepseek_model' => $rows->get('ai.deepseek_model')->setting_value ?? 'deepseek-chat',
            'deepseek_key_configured' => $rows->has('ai.deepseek_api_key') && !empty($rows->get('ai.deepseek_api_key')->setting_value),
        ];
    }

    public function savePlatformSettings(array $data): array
    {
        $plainKeys = [
            'openai_model' => 'ai.openai_model',
            'gemini_model' => 'ai.gemini_model',
            'deepseek_model' => 'ai.deepseek_model',
        ];
        foreach ($plainKeys as $field => $settingKey) {
            if (!empty($data[$field])) {
                DB::table('system_settings')->updateOrInsert(
                    ['setting_key' => $settingKey],
                    ['setting_value' => trim((string) $data[$field]), 'is_encrypted' => false, 'updated_at' => now(), 'created_at' => now()]
                );
            }
        }

        $secretKeys = [
            'openai_api_key' => 'ai.openai_api_key',
            'gemini_api_key' => 'ai.gemini_api_key',
            'deepseek_api_key' => 'ai.deepseek_api_key',
        ];
        foreach ($secretKeys as $field => $settingKey) {
            if (!empty($data[$field]) && trim((string) $data[$field]) !== '') {
                DB::table('system_settings')->updateOrInsert(
                    ['setting_key' => $settingKey],
                    ['setting_value' => Crypt::encryptString(trim((string) $data[$field])), 'is_encrypted' => true, 'updated_at' => now(), 'created_at' => now()]
                );
            }
        }

        return $this->getPlatformSettings();
    }

    private function resolveActiveConfig(int $orgId, ?string $preferredProvider): object
    {
        if ($preferredProvider === 'deepseek') {
            $dsKey = DB::table('system_settings')->where('setting_key', "org.{$orgId}.ai.deepseek_api_key")->first();
            if ($dsKey && !empty($dsKey->setting_value)) {
                $dsModel = DB::table('system_settings')->where('setting_key', "org.{$orgId}.ai.deepseek_model")->first();
                return (object) [
                    'provider' => 'deepseek',
                    'model_name' => $dsModel->setting_value ?? 'deepseek-chat',
                    'api_key_encrypted' => $dsKey->setting_value,
                ];
            }
        }

        $query = DB::table('ai_configurations')
            ->where('organisation_id', $orgId)
            ->where('is_active', true);

        if ($preferredProvider !== null && in_array($preferredProvider, ['openai', 'gemini'], true)) {
            $query->where('provider', $preferredProvider);
        }

        $config = $preferredProvider === 'deepseek' ? null : $query->first();
        if ($config) {
            return $config;
        }

        // Fallback to Super Admin platform-level encrypted AI keys in system_settings
        $providersToCheck = ($preferredProvider !== null && in_array($preferredProvider, ['openai', 'gemini', 'deepseek'], true))
            ? [$preferredProvider]
            : ['openai', 'gemini', 'deepseek'];

        $defaultModels = [
            'openai' => 'gpt-4o-mini',
            'gemini' => 'gemini-2.0-flash',
            'deepseek' => 'deepseek-chat',
        ];

        foreach ($providersToCheck as $p) {
            $keyRow = DB::table('system_settings')->where('setting_key', "ai.{$p}_api_key")->first();
            if ($keyRow && !empty($keyRow->setting_value)) {
                $modelRow = DB::table('system_settings')->where('setting_key', "ai.{$p}_model")->first();
                return (object) [
                    'provider' => $p,
                    'model_name' => $modelRow->setting_value ?? $defaultModels[$p],
                    'api_key_encrypted' => $keyRow->setting_value,
                ];
            }
        }

        throw new RuntimeException('No active AI provider configured. Enter an OpenAI, Google Gemini, or DeepSeek API key in the Super Admin Console or Organisation AI settings.');
    }

    private function buildFinancialContext(int $orgId): array
    {
        $org = DB::table('organisations')->where('id', $orgId)->first();
        $tb = $this->reportingService->trialBalance($orgId);
        $is = $this->reportingService->incomeStatement($orgId);
        $bs = $this->reportingService->balanceSheet($orgId);

        return [
            'organisation' => $org->legal_name ?? "Org #{$orgId}",
            'functional_currency' => $org->functional_currency ?? 'NGN',
            'trial_balance_totals' => [
                'total_debit' => $tb['total_debit'] ?? '0.0000',
                'total_credit' => $tb['total_credit'] ?? '0.0000',
                'is_balanced' => $tb['is_balanced'] ?? true,
            ],
            'income_statement' => [
                'total_revenue' => $is['total_revenue'] ?? '0.0000',
                'total_expenses' => $is['total_expenses'] ?? '0.0000',
                'net_profit' => $is['net_profit'] ?? '0.0000',
            ],
            'balance_sheet' => [
                'total_assets' => $bs['total_assets'] ?? '0.0000',
                'total_liabilities_and_equity' => $bs['total_liabilities_and_equity'] ?? '0.0000',
                'is_reconciled' => $bs['is_reconciled'] ?? true,
            ],
        ];
    }

    private function callOpenAi(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        ?string $imageBase64 = null,
        ?string $mimeType = null
    ): string {
        $userContent = $imageBase64
            ? [
                ['type' => 'text', 'text' => $userPrompt],
                [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . ($mimeType ?: 'image/jpeg') . ';base64,' . $imageBase64],
                ],
            ]
            : $userPrompt;

        $response = Http::withToken($apiKey)
            ->timeout(45)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userContent],
                ],
                'temperature' => 0.2,
            ]);

        if (!$response->successful()) {
            $err = $response->json('error.message') ?? $response->body();
            throw new RuntimeException("OpenAI API error ({$response->status()}): {$err}");
        }

        return (string) ($response->json('choices.0.message.content') ?? '');
    }

    private function callGemini(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        ?string $imageBase64 = null,
        ?string $mimeType = null
    ): string {
        $parts = [['text' => $userPrompt]];
        if ($imageBase64) {
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $mimeType ?: 'image/jpeg',
                    'data' => $imageBase64,
                ],
            ];
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

        $response = Http::timeout(45)->post($url, [
            'system_instruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                ['role' => 'user', 'parts' => $parts],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
            ],
        ]);

        if (!$response->successful()) {
            $err = $response->json('error.message') ?? $response->body();
            throw new RuntimeException("Google Gemini API error ({$response->status()}): {$err}");
        }

        return (string) ($response->json('candidates.0.content.parts.0.text') ?? '');
    }

    private function callDeepSeek(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt
    ): string {
        $response = Http::withToken($apiKey)
            ->timeout(45)
            ->post('https://api.deepseek.com/chat/completions', [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'temperature' => 0.2,
            ]);

        if (!$response->successful()) {
            $err = $response->json('error.message') ?? $response->body();
            throw new RuntimeException("DeepSeek API error ({$response->status()}): {$err}");
        }

        return (string) ($response->json('choices.0.message.content') ?? '');
    }
}
