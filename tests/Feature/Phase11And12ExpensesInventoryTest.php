<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Expenses\Services\ExpenseService;
use App\Domains\Inventory\Services\InventoryValuationService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Support\Money\DecimalMath;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Phase11And12ExpensesInventoryTest extends TestCase
{
    use RefreshDatabase;

    private ExecutionContext $ctx;
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ops Controller',
            'email' => 'ops@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'Inventory Ops Ltd'])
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
        app(PeriodManagementService::class)->createFinancialYearWithPeriods($this->ctx, 'FY 2026', '2026-01-01', '2026-12-31');

        foreach (['1000', '1200', '2050', '4000', '5000', '6100'] as $code) {
            $this->accounts[$code] = (int) DB::table('chart_of_accounts')
                ->where('organisation_id', $this->ctx->organisationId)
                ->where('code', $code)
                ->value('id');
        }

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

    public function test_phase11_expense_and_phase12_at20_fifo_depletion_and_ledger_parity(): void
    {
        $expSvc = app(ExpenseService::class);
        $invSvc = app(InventoryValuationService::class);
        $reports = app(FinancialReportingService::class);

        // 1. Phase 11: Record & Post ₦25,000 Utilities Expense
        $catId = DB::table('expense_categories')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'UTIL',
            'name' => 'Utilities',
            'expense_account_id' => $this->accounts['6100'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $expSvc->recordAndPostExpense($this->ctx, [
            'category_id' => $catId,
            'bank_gl_account_id' => $this->accounts['1000'],
            'expense_date' => '2026-12-02',
            'amount' => '25000.0000',
        ]);

        // 2. Phase 12 (AT-20): FIFO Cost Layers + Exact COGS + GL Parity
        $pCatId = DB::table('product_categories')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'ELEC',
            'name' => 'Electronics',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $whId = DB::table('warehouses')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'WH-LAG',
            'name' => 'Lagos Main Warehouse',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $prodId = DB::table('products')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'category_id' => $pCatId,
            'sku' => 'SKU-LAPTOP-01',
            'name' => 'Enterprise Laptop',
            'product_type' => 'inventory',
            'inventory_account_id' => $this->accounts['1200'],
            'cogs_account_id' => $this->accounts['5000'],
            'revenue_account_id' => $this->accounts['4000'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Layer 1: 100 units @ 2,000 = 200,000 | Layer 2: 50 units @ 2,500 = 125,000
        $invSvc->receiveStock($this->ctx, $prodId, $whId, '2026-12-01', '100', '2000', 'grn-layer-1');
        $invSvc->receiveStock($this->ctx, $prodId, $whId, '2026-12-02', '50', '2500', 'grn-layer-2');

        // Sell 120 units -> FIFO COGS = (100 * 2,000) + (20 * 2,500) = 250,000.0000
        $issue = $invSvc->issueStockFifo($this->ctx, $prodId, $whId, '2026-12-02', '120', 'sale-fifo-1');
        $this->assertSame('250000.0000', DecimalMath::round4((string) $issue->total_cost));

        // Remaining FIFO value = 30 * 2,500 = 75,000.0000 == GL Inventory Asset (1200)
        $parity = $invSvc->verifyInventoryToLedgerParity($this->ctx->organisationId, $this->accounts['1200']);
        $this->assertTrue($parity['is_reconciled']);
        $this->assertSame('75000.0000', $parity['subledger_fifo_value']);
        $this->assertSame('0.0000', $parity['variance']);
        $this->assertTrue($reports->balanceSheet($this->ctx->organisationId)['is_reconciled']);
    }
}
