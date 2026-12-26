<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Database\Seeders\HamsSuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IntegrationPhase1BillingWebhooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);
        $this->seed(HamsSuperAdminSeeder::class);
    }

    public function test_plans_list_and_paystack_webhook_hmac_verification_and_idempotency(): void
    {
        $this->getJson('/api/v1/billing/plans')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // 1. Invalid Paystack HMAC -> MUST return 401
        $this->postJson('/api/v1/webhooks/paystack', ['event' => 'charge.success'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INVALID_WEBHOOK_SIGNATURE');

        // 2. Valid Paystack HMAC -> 200 OK & activates subscription idempotently
        config(['services.paystack.secret_key' => 'sk_test_hams_secret']);
        $tenantId = (int) DB::table('tenants')->value('id');
        $body = json_encode([
            'event' => 'charge.success',
            'data' => ['metadata' => ['tenant_id' => $tenantId, 'plan_code' => 'professional']],
        ]);
        $sig = hash_hmac('sha512', (string) $body, 'sk_test_hams_secret');

        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $body)->assertOk();

        // Duplicate replay -> still exactly 1 active subscription
        $this->call('POST', '/api/v1/webhooks/paystack', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => $sig,
        ], $body)->assertOk();

        $this->assertSame(1, DB::table('subscriptions')->where('tenant_id', $tenantId)->where('status', 'active')->count());
    }
}
