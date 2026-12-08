<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use Database\Seeders\HamsFoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class Phase2TenancyAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
    }

    public function test_standalone_register_login_me_and_logout_flow(): void
    {
        $register = $this->postJson('/api/v1/auth/register', [
            'name' => 'Chartered Accountant',
            'email' => 'ca@hams.test',
            'password' => 'StrongPass#2026!',
        ]);

        $register->assertCreated()->assertJsonStructure(['user', 'tenant', 'token']);
        $token = $register->json('token');

        $me = $this->withToken($token)->getJson('/api/v1/auth/me');
        $me->assertOk()
            ->assertJsonPath('context.is_standalone', true)
            ->assertJsonPath('user.email', 'ca@hams.test');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
    }

    public function test_account_locks_after_five_failed_login_attempts(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Finance Manager',
            'email' => 'fm@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'fm@hams.test',
                'password' => 'WrongPassword123',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => 'fm@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertStatus(423)
            ->assertJsonPath('error.code', 'ACCOUNT_LOCKED');
    }

    public function test_cross_tenant_header_spoofing_is_rejected_in_saas_mode(): void
    {
        config(['hams.deployment_mode' => 'saas']);

        $resA = $this->postJson('/api/v1/auth/register', [
            'name' => 'Tenant A Admin',
            'email' => 'a@tenant.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Alpha Corp',
        ])->assertCreated();

        $resB = $this->postJson('/api/v1/auth/register', [
            'name' => 'Tenant B Admin',
            'email' => 'b@tenant.test',
            'password' => 'StrongPass#2026!',
            'tenant_name' => 'Beta Corp',
        ])->assertCreated();

        $tokenA = $resA->json('token');
        $tenantBId = $resB->json('tenant.id');

        // User A spoofs X-Tenant-ID for Tenant B -> MUST be 403 CROSS_TENANT_FORBIDDEN
        $this->withToken($tokenA)
            ->withHeader('X-Tenant-ID', (string) $tenantBId)
            ->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'CROSS_TENANT_FORBIDDEN');
    }

    public function test_suspended_tenant_is_blocked(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Standalone User',
            'email' => 'user@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        Tenant::query()->where('id', $res->json('tenant.id'))->update(['status' => 'suspended']);

        $this->withToken($res->json('token'))
            ->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'TENANT_SUSPENDED');
    }
}
