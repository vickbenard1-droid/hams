<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\FixedAssets\Services\FixedAssetService;
use App\Domains\Payroll\Services\PayrollService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Support\Money\DecimalMath;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Phase13To15AssetsPayrollTaxTest extends TestCase
{
    use RefreshDatabase;

    private ExecutionContext $ctx;
    private int $decPeriodId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Finance Controller',
            'email' => 'fc@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'Enterprise Ops Ltd'])
            ->assertCreated()
            ->json('data');

        $this->ctx = new ExecutionContext(
            tenantId: (int) $auth->json('tenant.id'),
            organisationId: (int) $org['id'],
            actingUserId: (int) $auth->json('user.id'),
            isStandalone: true,
        );
        app(TenantContextManager::class)->set($this->ctx);

        app(NigeriaIfrsCoaTemplateService::class)->seedForCurrentOrganisation();
        $fy = app(PeriodManagementService::class)->createFinancialYearWithPeriods($this->ctx, 'FY 2026', '2026-01-01', '2026-12-31');
        $this->decPeriodId = (int) DB::table('accounting_periods')
            ->where('financial_year_id', $fy->id)
            ->where('period_number', 12)
            ->value('id');

        DB::table('journals')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'GJ',
            'name' => 'General Journal',
            'journal_type' => 'general',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_phase13_depreciation_and_phase14_payroll_reconcile_to_gl(): void
    {
        $faSvc = app(FixedAssetService::class);
        $paySvc = app(PayrollService::class);
        $reports = app(FinancialReportingService::class);

        $acc = fn (string $code): int => (int) DB::table('chart_of_accounts')
            ->where('organisation_id', $this->ctx->organisationId)
            ->where('code', $code)
            ->value('id');

        // 1. Phase 13: Fixed Asset Monthly Depreciation (₦2,000,000 / 60 mos = ₦33,333.3333)
        $catId = DB::table('asset_categories')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'EQUIP',
            'name' => 'Office Equipment',
            'asset_account_id' => $acc('1500'),
            'accum_dep_account_id' => $acc('1590'),
            'dep_expense_account_id' => $acc('6300'),
            'default_useful_life_months' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assetId = DB::table('fixed_assets')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'category_id' => $catId,
            'asset_code' => 'FA-001',
            'name' => 'Server Rack',
            'acquisition_date' => '2026-01-01',
            'acquisition_cost' => '2000000.0000',
            'residual_value' => '0.0000',
            'useful_life_months' => 60,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dep = $faSvc->runMonthlyDepreciation($this->ctx, $assetId, $this->decPeriodId, '2026-12-31', 'dep-fa001-202612');
        $this->assertSame('33333.3333', DecimalMath::round4((string) $dep->depreciation_amount));

        // 2. Phase 14 (AT-22): Payroll Run (Gross ₦1,000,000; 8% Emp / 10% Empr Pension; ₦120,000 PAYE; ₦800,000 Net)
        DB::table('employees')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'employee_code' => 'EMP-001',
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'email' => 'ada@hams.test',
            'monthly_gross' => '1000000.0000',
            'monthly_pensionable_bht' => '1000000.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $run = $paySvc->processPayrollRun($this->ctx, $this->decPeriodId, '2026-12-31', '0.08', '0.10', '120000.0000', 'payroll-202612');
        $this->assertSame('800000.0000', DecimalMath::round4((string) $run->total_net));
        $this->assertSame('180000.0000', DecimalMath::add((string) $run->total_employee_pension, (string) $run->total_employer_pension));
        $this->assertTrue($reports->balanceSheet($this->ctx->organisationId)['is_reconciled']);
    }
}
