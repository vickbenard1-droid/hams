<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Phase3OrganisationAndDelegationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);
    }

    public function test_all_19_rbac_roles_are_seeded(): void
    {
        $this->assertSame(19, DB::table('roles')->count());
    }

    public function test_organisation_and_branch_isolation_between_users(): void
    {
        config(['hams.deployment_mode' => 'saas', 'hams.enforce_subscription_writes' => false]);

        $resA = $this->postJson('/api/v1/auth/register', [
            'name' => 'Owner A',
            'email' => 'ownerA@hams.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Tenant A',
        ])->assertCreated();

        $resB = $this->postJson('/api/v1/auth/register', [
            'name' => 'Owner B',
            'email' => 'ownerB@hams.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Tenant B',
        ])->assertCreated();

        $orgA = $this->withToken($resA->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'Alpha Nigeria Ltd'])
            ->assertCreated()
            ->json('data');

        $this->withToken($resA->json('token'))
            ->postJson("/api/v1/organisations/{$orgA['id']}/branches", ['code' => 'HQ', 'name' => 'Lagos HQ', 'is_head_office' => true])
            ->assertCreated();

        // Owner B cannot access Org A's branches -> 403 ORGANISATION_ACCESS_DENIED
        $this->app['auth']->forgetGuards();
        $this->withToken($resB->json('token'))
            ->getJson("/api/v1/organisations/{$orgA['id']}/branches")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ORGANISATION_ACCESS_DENIED');
    }

    public function test_cross_tenant_firm_delegation_access_and_instant_revocation(): void
    {
        config(['hams.deployment_mode' => 'saas', 'hams.enforce_subscription_writes' => false]);

        // Client Owner (Tenant A) + Firm Accountant (Tenant B)
        $clientRes = $this->postJson('/api/v1/auth/register', [
            'name' => 'Client Owner',
            'email' => 'client@alpha.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Client Tenant',
        ])->assertCreated();

        $firmRes = $this->postJson('/api/v1/auth/register', [
            'name' => 'Firm Chartered Accountant',
            'email' => 'ca@firm.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Apex Accounting Firm',
        ])->assertCreated();

        $clientOrg = $this->withToken($clientRes->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'Alpha Trading Ltd'])
            ->assertCreated()
            ->json('data');

        // Create Firm, Firm Staff, Engagement, Client-Consented Delegation, Staff Assignment
        $firmId = DB::table('accounting_firms')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $firmRes->json('tenant.id'),
            'firm_name' => 'Apex Chartered Accountants',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $firmStaffId = DB::table('firm_staff')->insertGetId([
            'firm_id' => $firmId,
            'user_id' => $firmRes->json('user.id'),
            'firm_role' => 'partner',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $engagementId = DB::table('firm_engagements')->insertGetId([
            'firm_id' => $firmId,
            'client_tenant_id' => $clientRes->json('tenant.id'),
            'client_organisation_uuid' => $clientOrg['uuid'],
            'engagement_number' => 'ENG-2026-001',
            'scope_summary' => 'Annual Statutory Accounting & Tax',
            'start_date' => now()->toDateString(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $delegationId = DB::table('client_delegations')->insertGetId([
            'firm_id' => $firmId,
            'engagement_id' => $engagementId,
            'client_tenant_id' => $clientRes->json('tenant.id'),
            'client_organisation_uuid' => $clientOrg['uuid'],
            'consented_by_user_id' => $clientRes->json('user.id'),
            'consented_at' => now(),
            'consent_ip' => '127.0.0.1',
            'permitted_modules' => json_encode(['accounting', 'reports']),
            'can_post_journals' => false,
            'can_approve_payments' => false,
            'expires_at' => now()->addMonths(6),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('client_staff_assignments')->insert([
            'delegation_id' => $delegationId,
            'firm_staff_id' => $firmStaffId,
            'assigned_role_name' => 'chartered_accountant',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. With active delegation: Firm Accountant accesses Client Org -> 200 OK & logged in client_access_logs
        $this->app['auth']->forgetGuards();
        $this->withToken($firmRes->json('token'))
            ->getJson("/api/v1/organisations/{$clientOrg['id']}/branches")
            ->assertOk();

        $this->assertSame(1, DB::table('client_access_logs')->where('delegation_id', $delegationId)->count());

        // 2. Client revokes delegation -> Very next request MUST return 403 immediately
        DB::table('client_delegations')->where('id', $delegationId)->update([
            'status' => 'revoked',
            'revoked_at' => now(),
            'revoked_by_user_id' => $clientRes->json('user.id'),
        ]);

        $this->withToken($firmRes->json('token'))
            ->getJson("/api/v1/organisations/{$clientOrg['id']}/branches")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ORGANISATION_ACCESS_DENIED');
    }
}
