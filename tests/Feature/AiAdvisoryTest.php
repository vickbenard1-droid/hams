<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Organisation;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AiAdvisoryTest extends TestCase
{
    use RefreshDatabase;

    private function createOrgContext(): array
    {
        $this->seed(\Database\Seeders\HamsFoundationSeeder::class);
        $this->seed(\Database\Seeders\HamsRbacSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'AI Tester',
            'email' => 'ai_' . uniqid() . '@example.com',
            'password' => 'StrongPass@2026!',
        ])->assertCreated();

        $user = User::findOrFail($reg->json('user.id'));
        $orgRes = $this->withToken($reg->json('token'))->postJson('/api/v1/organisations', [
            'legal_name' => 'AI Advisory Ltd',
        ])->assertCreated();

        $org = Organisation::findOrFail($orgRes->json('data.id'));

        return [$user, $org];
    }

    public function test_byok_keys_are_encrypted_and_never_returned_in_plaintext(): void
    {
        [$user, $org] = $this->createOrgContext();

        $save = $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/config", [
            'provider' => 'openai',
            'model_name' => 'gpt-4o-mini',
            'api_key' => 'sk-test-secret-key-9999',
            'is_active' => true,
        ]);

        $save->assertOk()
            ->assertJsonPath('data.openai.key_configured', true)
            ->assertJsonPath('data.openai.model_name', 'gpt-4o-mini');

        $this->assertStringNotContainsString('sk-test-secret-key-9999', $save->getContent());

        $rawRow = DB::table('ai_configurations')
            ->where('organisation_id', $org->id)
            ->where('provider', 'openai')
            ->first();
        $this->assertNotSame('sk-test-secret-key-9999', $rawRow->api_key_encrypted);
    }

    public function test_openai_advisory_chat_and_gemini_ocr_extract_drafts(): void
    {
        [$user, $org] = $this->createOrgContext();

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/config", [
            'provider' => 'openai',
            'model_name' => 'gpt-4o-mini',
            'api_key' => 'sk-openai-fake',
            'is_active' => true,
        ])->assertOk();

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/config", [
            'provider' => 'gemini',
            'model_name' => 'gemini-2.0-flash',
            'api_key' => 'AIza-gemini-fake',
            'is_active' => true,
        ])->assertOk();

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Your Trial Balance is balanced. Advisory only.']],
                ],
            ], 200),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => json_encode([
                                    'vendor_name' => 'Lagos Office Supplies Ltd',
                                    'invoice_number' => 'INV-9001',
                                    'invoice_date' => '2026-12-26',
                                    'currency' => 'NGN',
                                    'subtotal' => '100000.0000',
                                    'vat_amount' => '7500.0000',
                                    'total_amount' => '107500.0000',
                                    'suggested_account_code' => '5200',
                                ])],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $chat = $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/chat", [
            'prompt' => 'Review my trial balance.',
            'provider' => 'openai',
        ]);
        $chat->assertOk()
            ->assertJsonPath('data.provider', 'openai')
            ->assertJsonPath('data.advisory_only', true);

        $ocr = $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/ocr", [
            'raw_text' => 'Lagos Office Supplies Ltd INV-9001 Total 107,500 NGN',
            'provider' => 'gemini',
        ]);
        $ocr->assertOk()
            ->assertJsonPath('data.provider', 'gemini')
            ->assertJsonPath('data.extracted.vendor_name', 'Lagos Office Supplies Ltd')
            ->assertJsonPath('data.status', 'pending');

        $suggestionId = $ocr->json('data.suggestion_id');
        $this->actingAs($user, 'sanctum')
            ->patchJson("/api/v1/organisations/{$org->id}/ai/suggestions/{$suggestionId}", [
                'status' => 'accepted_as_draft',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted_as_draft');
    }

    public function test_deepseek_super_admin_key_fallback_and_advisory_chat(): void
    {
        [$user, $org] = $this->createOrgContext();
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/ai-settings', [
            'deepseek_model' => 'deepseek-chat',
            'deepseek_api_key' => 'sk-deepseek-platform-secret',
        ])->assertOk()
            ->assertJsonPath('data.deepseek_key_configured', true)
            ->assertJsonPath('data.deepseek_model', 'deepseek-chat');

        $this->app['auth']->forgetGuards();

        Http::fake([
            'https://api.deepseek.com/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'DeepSeek advisory: Balance Sheet is reconciled.']],
                ],
            ], 200),
        ]);

        $this->actingAs($user, 'sanctum')->postJson("/api/v1/organisations/{$org->id}/ai/chat", [
            'prompt' => 'Check my balance sheet.',
            'provider' => 'deepseek',
        ])->assertOk()
            ->assertJsonPath('data.provider', 'deepseek')
            ->assertJsonPath('data.model', 'deepseek-chat')
            ->assertJsonPath('data.advisory_only', true);
    }
}
