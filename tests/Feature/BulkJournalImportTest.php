<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class BulkJournalImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_excel_csv_journal_import_creates_accounting_year_and_posts_balanced_entries(): void
    {
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Excel Migrator',
            'email' => 'excel_' . uniqid() . '@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $token = $auth->json('token');
        $orgId = (int) $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Excel Migration Ltd'])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$orgId}/accounting/coa/seed-nigeria-ifrs")
            ->assertCreated();

        $res = $this->withToken($token)
            ->postJson("/api/v1/organisations/{$orgId}/accounting/journals/bulk-import", [
                'financial_year_name' => 'FY 2025',
                'financial_year_start' => '2025-01-01',
                'financial_year_end' => '2025-12-31',
                'rows' => [
                    [
                        'group_ref' => 'IMP-001',
                        'transaction_date' => '2025-01-15',
                        'description' => 'Opening Capital',
                        'account_code' => '1010',
                        'debit' => 500000,
                        'credit' => 0,
                        'currency_code' => 'NGN',
                        'exchange_rate' => 1,
                    ],
                    [
                        'group_ref' => 'IMP-001',
                        'transaction_date' => '2025-01-15',
                        'description' => 'Opening Capital',
                        'account_code' => '3000',
                        'debit' => 0,
                        'credit' => 500000,
                        'currency_code' => 'NGN',
                        'exchange_rate' => 1,
                    ],
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.financial_year', 'FY 2025')
            ->assertJsonPath('data.imported_count', 1);

        $tb = $this->withToken($token)
            ->getJson("/api/v1/organisations/{$orgId}/accounting/reports/trial-balance")
            ->assertOk();

        $this->assertSame('500000.0000', $tb->json('data.total_debit'));
        $this->assertSame('500000.0000', $tb->json('data.total_credit'));
    }
}
