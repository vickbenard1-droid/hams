<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Billing\Services\FeatureGateService;
use App\Domains\Consolidation\Services\ConsolidationService;
use App\Domains\Tenancy\Context\ExecutionContext;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Phase16To20ConsolidationAiSaasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);
    }

    public function test_at16_consolidation_snapshots_and_at26_dual_mode_feature_gate(): void
    {
        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Group CFO',
            'email' => 'cfo@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $token = $auth->json('token');
        $tenantId = (int) $auth->json('tenant.id');

        $parent = $this->withToken($token)->postJson('/api/v1/organisations', ['legal_name' => 'HAMS Holdings Plc'])->assertCreated()->json('data');
        $sub = $this->withToken($token)->postJson('/api/v1/organisations', ['legal_name' => 'HAMS Nigeria Sub Ltd'])->assertCreated()->json('data');

        $ctx = new ExecutionContext(tenantId: $tenantId, organisationId: (int) $parent['id'], actingUserId: (int) $auth->json('user.id'), isStandalone: true);

        $groupId = DB::table('consolidation_groups')->insertGetId([
            'tenant_id' => $tenantId,
            'organisation_id' => $parent['id'],
            'name' => 'HAMS Africa Group',
            'presentation_currency' => 'NGN',
            'parent_organisation_uuid' => $parent['uuid'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('consolidation_entities')->insert([
            [
                'tenant_id' => $tenantId,
                'organisation_id' => $parent['id'],
                'group_id' => $groupId,
                'entity_organisation_id' => $parent['id'],
                'entity_organisation_uuid' => $parent['uuid'],
                'relationship_type' => 'parent',
                'ownership_percentage' => 100.00,
                'nci_percentage' => 0.00,
                'accounting_method' => 'full_consolidation',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantId,
                'organisation_id' => $parent['id'],
                'group_id' => $groupId,
                'entity_organisation_id' => $sub['id'],
                'entity_organisation_uuid' => $sub['uuid'],
                'relationship_type' => 'subsidiary',
                'ownership_percentage' => 80.00,
                'nci_percentage' => 20.00,
                'accounting_method' => 'full_consolidation',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 1. AT-16: Immutable SHA-256 Consolidation Snapshots
        $run = app(ConsolidationService::class)->executeConsolidationRun($ctx, $groupId, '2026-12-31');
        $this->assertSame(1, $run['run_version']);
        $this->assertCount(2, $run['snapshots']);
        $this->assertSame(2, DB::table('consolidation_snapshots')->where('consolidation_run_id', $run['consolidation_run_id'])->count());

        // 2. AT-26: Dual-mode FeatureGate (standalone = unlimited, saas = plan-enforced)
        $gate = app(FeatureGateService::class);
        config(['hams.deployment_mode' => 'standalone']);
        $this->assertTrue($gate->canUseFeature($tenantId, 'organisations.max', 999));

        config(['hams.deployment_mode' => 'saas']);
        $planId = DB::table('subscription_plans')->insertGetId([
            'code' => 'starter',
            'name' => 'Starter Plan',
            'billing_cycle' => 'monthly',
            'currency_code' => 'NGN',
            'price' => '25000.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('plan_features')->insert([
            'plan_id' => $planId,
            'feature_key' => 'organisations.max',
            'limit_value' => 2,
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('subscriptions')->insert([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
            'gateway' => 'paystack',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertTrue($gate->canUseFeature($tenantId, 'organisations.max', 1));
        $this->assertFalse($gate->canUseFeature($tenantId, 'organisations.max', 2));
    }
}
