<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Receivables\Services\AccountsReceivableService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Support\Money\DecimalMath;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Phase8ReceivablesTest extends TestCase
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
            'name' => 'AR Accountant',
            'email' => 'ar@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'AR Test Corp Ltd'])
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

        foreach (['1000', '1100', '2100', '4000', '4900'] as $code) {
            $this->accounts[$code] = (int) DB::table('chart_of_accounts')
                ->where('organisation_id', $this->ctx->organisationId)
                ->where('code', $code)
                ->value('id');
        }

        DB::table('journals')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'SJ',
            'name' => 'Sales Journal',
            'journal_type' => 'sales',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_at05_partial_foreign_currency_invoice_settlement_posts_realised_fx_gain(): void
    {
        $ar = app(AccountsReceivableService::class);
        $reports = app(FinancialReportingService::class);

        $customerId = DB::table('customers')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'CUST-USD-01',
            'name' => 'Global Export Client',
            'currency_code' => 'USD',
            'receivable_account_id' => $this->accounts['1100'],
            'payment_terms_days' => 30,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Post USD 1,000 invoice @ NGN 1,500/USD (= NGN 1,500,000)
        $invoice = $ar->createAndPostInvoice($this->ctx, [
            'customer_id' => $customerId,
            'invoice_date' => '2026-12-02',
            'currency_code' => 'USD',
            'exchange_rate' => '1500.00000000',
            'items' => [
                [
                    'revenue_account_id' => $this->accounts['4000'],
                    'description' => 'Consulting Services',
                    'quantity' => '1',
                    'unit_price' => '1000.0000',
                    'tax_amount' => '0.0000',
                ],
            ],
        ]);

        $this->assertSame('1000.0000', DecimalMath::round4((string) $invoice->grand_total));

        // 2. Partial Settlement: USD 400 @ NGN 1,550/USD -> Bank +620,000 | AR -600,000 | Realised FX Gain +20,000
        $ar->postReceiptAndAllocate($this->ctx, [
            'sales_invoice_id' => $invoice->id,
            'bank_gl_account_id' => $this->accounts['1000'],
            'receipt_date' => '2026-12-02',
            'amount' => '400.0000',
            'exchange_rate' => '1550.00000000',
        ]);

        $updatedInvoice = DB::table('sales_invoices')->find($invoice->id);
        $this->assertSame('partially_paid', $updatedInvoice->status);
        $this->assertSame('600.0000', DecimalMath::round4((string) $updatedInvoice->balance_due));

        // Verify Realised FX Gain (4900) = -20,000.0000 (Credit) and Balance Sheet reconciles 100%
        $fxGainSigned = DecimalMath::round4((string) DB::table('account_balances')->where('account_id', $this->accounts['4900'])->value('signed_closing_functional'));
        $this->assertSame('-20000.0000', $fxGainSigned);
        $this->assertTrue($reports->balanceSheet($this->ctx->organisationId)['is_reconciled']);
    }
}
