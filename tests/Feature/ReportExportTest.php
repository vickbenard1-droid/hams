<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_and_statutory_pdf_exports_work_for_all_financial_statements(): void
    {
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Export Auditor',
            'email' => 'export_' . uniqid() . '@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $token = $auth->json('token');
        $orgId = $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Export Test Corp Ltd'])
            ->assertCreated()
            ->json('data.id');

        foreach (['trial-balance', 'income-statement', 'balance-sheet'] as $report) {
            $csv = $this->withToken($token)
                ->get("/api/v1/organisations/{$orgId}/accounting/reports/{$report}/export?format=csv");
            $csv->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
            $this->assertStringContainsString('Export Test Corp Ltd', $csv->getContent());

            $pdf = $this->withToken($token)
                ->get("/api/v1/organisations/{$orgId}/accounting/reports/{$report}/export?format=pdf");
            $pdf->assertOk();
            $this->assertStringContainsString('Export Test Corp Ltd', $pdf->getContent());
            $this->assertStringContainsString('Print / Save as PDF', $pdf->getContent());
        }

        $this->withToken($token)
            ->get("/api/v1/organisations/{$orgId}/accounting/reports/unknown-report/export?format=csv")
            ->assertStatus(422);
    }
}
