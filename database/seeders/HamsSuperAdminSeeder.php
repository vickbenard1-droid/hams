<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class HamsSuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::query()->firstOrCreate(
            ['slug' => 'standalone-default'],
            [
                'name' => 'HAMS Platform Root',
                'mode' => 'standalone',
                'status' => 'active',
                'db_tier' => 'shared',
                'db_connection_key' => 'shared',
            ]
        );

        User::query()->updateOrCreate(
            ['email' => 'superadmin@solidschooldigitals.xyz'],
            [
                'primary_tenant_id' => $tenant->id,
                'name' => 'HAMS Super Administrator',
                'password' => Hash::make('Hams@SuperAdmin2026!'),
                'is_super_admin' => true,
                'is_active' => true,
                'email_verified_at' => now(),
            ]
        );

        // Seed Commercial SaaS Plans
        $plans = [
            ['code' => 'starter', 'name' => 'Starter Business', 'billing_cycle' => 'monthly', 'currency_code' => 'NGN', 'price' => '25000.0000', 'trial_days' => 14],
            ['code' => 'professional', 'name' => 'Professional & Accounting Firms', 'billing_cycle' => 'monthly', 'currency_code' => 'NGN', 'price' => '75000.0000', 'trial_days' => 14],
            ['code' => 'enterprise', 'name' => 'Enterprise Multi-Company', 'billing_cycle' => 'monthly', 'currency_code' => 'NGN', 'price' => '250000.0000', 'trial_days' => 30],
        ];

        foreach ($plans as $plan) {
            DB::table('subscription_plans')->updateOrInsert(
                ['code' => $plan['code']],
                array_merge($plan, ['is_active' => true, 'created_at' => now(), 'updated_at' => now()])
            );
        }
    }
}
