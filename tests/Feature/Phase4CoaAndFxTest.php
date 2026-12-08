<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class Phase4CoaAndFxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);
    }

    public function test_seed_nigeria_ifrs_coa_and_manage_exchange_rates(): void
    {
        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Chief Accountant',
            'email' => 'chief@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $token = $auth->json('token');

        $org = $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Lagos Enterprise Ltd'])
            ->assertCreated()
            ->json('data');

        // 1. Seed Nigeria/IFRS COA Template (29 standard accounts)
        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$org['id']}/accounting/coa/seed-nigeria-ifrs")
            ->assertCreated()
            ->assertJsonPath('seeded_accounts', 29);

        $accounts = $this->withToken($token)
            ->getJson("/api/v1/organisations/{$org['id']}/accounting/accounts")
            ->assertOk()
            ->json('data');

        $this->assertCount(29, $accounts);

        // 2. Store historical FX rate (1 USD = 1520.00000000 NGN)
        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$org['id']}/accounting/exchange-rates", [
                'from_currency' => 'USD',
                'to_currency' => 'NGN',
                'rate' => '1520.00000000',
                'rate_type' => 'spot',
                'rate_date' => '2026-12-02',
            ])
            ->assertCreated()
            ->assertJsonPath('data.from_currency', 'USD');

        // 3. Reject zero/negative FX rate
        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$org['id']}/accounting/exchange-rates", [
                'from_currency' => 'EUR',
                'to_currency' => 'NGN',
                'rate' => '0',
                'rate_date' => '2026-12-02',
            ])
            ->assertUnprocessable();
    }
}
