<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class HamsFoundationSeeder extends Seeder
{
    public function run(): void
    {
        Tenant::query()->firstOrCreate(
            ['slug' => 'standalone-default'],
            [
                'name' => 'Default Standalone Organisation',
                'mode' => 'standalone',
                'status' => 'active',
                'db_tier' => 'shared',
                'db_connection_key' => 'shared',
            ]
        );

        $currencies = [
            ['code' => 'NGN', 'name' => 'Nigerian Naira', 'symbol' => '₦', 'decimal_places' => 2],
            ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2],
            ['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'decimal_places' => 2],
            ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2],
        ];

        foreach ($currencies as $currency) {
            DB::table('currencies')->updateOrInsert(
                ['code' => $currency['code']],
                array_merge($currency, ['is_active' => true, 'created_at' => now(), 'updated_at' => now()])
            );
        }
    }
}
