<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SubscriptionGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_unsubscribed_saas_user_can_view_dashboard_but_cannot_write_while_superadmin_is_exempt(): void
    {
        config(['hams.deployment_mode' => 'saas']);
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Free User',
            'email' => 'free_' . uniqid() . '@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated()
            ->assertJsonPath('has_active_subscription', false);

        $token = $reg->json('token');
        $tenantId = (int) $reg->json('tenant.id');

        // Read-only dashboard viewing is allowed
        $this->withToken($token)->getJson('/api/v1/organisations')->assertOk();

        // Write action is blocked with HTTP 402 SUBSCRIPTION_REQUIRED
        $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Blocked Corp'])
            ->assertStatus(402)
            ->assertJsonPath('error.code', 'SUBSCRIPTION_REQUIRED');

        // Activate subscription for tenant -> writes now succeed
        $planId = DB::table('subscription_plans')->insertGetId([
            'code' => 'starter_test',
            'name' => 'Starter Test',
            'billing_cycle' => 'monthly',
            'currency_code' => 'NGN',
            'price' => '25000.0000',
            'trial_days' => 14,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Subscribed Corp'])
            ->assertCreated();

        // Super Admin is always exempt even without a subscription
        $this->app['auth']->forgetGuards();
        $admin = User::factory()->create([
            'primary_tenant_id' => $tenantId,
            'is_super_admin' => true,
        ]);
        DB::table('subscriptions')->where('tenant_id', $tenantId)->delete();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/organisations', ['legal_name' => 'SuperAdmin Corp'])
            ->assertCreated();
    }
}
