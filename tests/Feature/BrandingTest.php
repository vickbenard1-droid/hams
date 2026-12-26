<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_branding_and_super_admin_branding_update(): void
    {
        $this->getJson('/api/v1/branding')
            ->assertOk()
            ->assertJsonPath('data.app_name', 'HAMS Enterprise');

        $regularUser = User::factory()->create(['is_super_admin' => false]);
        $this->actingAs($regularUser, 'sanctum')
            ->postJson('/api/v1/admin/branding', ['app_name' => 'Unauthorized Brand'])
            ->assertForbidden();

        $this->app['auth']->forgetGuards();

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/branding', [
                'app_name' => 'SolidSchool Accounting',
                'tagline' => 'Enterprise IFRS Platform',
                'primary_color' => '#0f766e',
                'invoice_footer' => 'All payments due within 30 days.',
            ])
            ->assertOk()
            ->assertJsonPath('data.app_name', 'SolidSchool Accounting')
            ->assertJsonPath('data.primary_color', '#0f766e');

        $this->getJson('/api/v1/branding')
            ->assertOk()
            ->assertJsonPath('data.app_name', 'SolidSchool Accounting');
    }
}
