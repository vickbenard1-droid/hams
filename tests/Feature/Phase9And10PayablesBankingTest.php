<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Banking\Services\BankingReconciliationService;
use App\Domains\Payables\Services\AccountsPayableService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use App\Support\Money\DecimalMath;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Phase9And10PayablesBankingTest extends TestCase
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
            'name' => 'AP & Treasury Manager',
            'email' => 'ap@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'AP Banking Corp Ltd'])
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

        foreach (['1000', '1300', '2000', '2110', '6100'] as $code) {
            $this->accounts[$code] = (int) DB::table('chart_of_accounts')
                ->where('organisation_id', $this->ctx->organisationId)
                ->where('code', $code)
                ->value('id');
        }

        DB::table('journals')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'PJ',
            'name' => 'Purchase Journal',
            'journal_type' => 'purchase',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_phase9_supplier_bill_with_vat_and_wht_and_payment_plus_phase10_bank_reconciliation(): void
    {
        $ap = app(AccountsPayableService::class);
        $banking = app(BankingReconciliationService::class);
        $reports = app(FinancialReportingService::class);

        $supplierId = DB::table('suppliers')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'SUP-001',
            'name' => 'Lagos Advisory Partners',
            'payable_account_id' => $this->accounts['2000'],
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Supplier Bill: ₦80,000 + 7.5% Input VAT (₦6,000) - 5% WHT (₦4,000) = Net Payable ₦82,000
        $bill = $ap->createAndPostBill($this->ctx, [
            'supplier_id' => $supplierId,
            'supplier_invoice_ref' => 'LAP-2026-88',
            'bill_date' => '2026-12-02',
            'expense_account_id' => $this->accounts['6100'],
            'subtotal' => '80000.0000',
            'tax_total' => '6000.0000',
            'wht_total' => '4000.0000',
        ]);

        $this->assertSame('82000.0000', DecimalMath::round4((string) $bill->net_payable));

        // 2. Pay Supplier Bill (₦82,000) -> AP clears to 0.0000; Bank becomes -82,000.0000
        $ap->paySupplierBill($this->ctx, [
            'supplier_bill_id' => $bill->id,
            'bank_gl_account_id' => $this->accounts['1000'],
            'payment_date' => '2026-12-02',
            'amount' => '82000.0000',
        ]);

        $apSigned = DecimalMath::round4((string) DB::table('account_balances')->where('account_id', $this->accounts['2000'])->value('signed_closing_functional'));
        $this->assertSame('0.0000', $apSigned);
        $this->assertTrue($reports->balanceSheet($this->ctx->organisationId)['is_reconciled']);

        // 3. Phase 10 Bank Reconciliation (AT-19): Unbalanced finalise MUST fail; 0.0000 succeeds
        $bankId = DB::table('bank_accounts')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'GTB-01',
            'account_name' => 'GTBank Operating',
            'bank_name' => 'GTBank',
            'account_number_encrypted' => Crypt::encryptString('0123456789'),
            'currency_code' => 'NGN',
            'gl_account_id' => $this->accounts['1000'],
            'account_type' => 'bank',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $banking->reconcile($this->ctx, $bankId, '2026-12-02', '-80000.0000', true);
            $this->fail('Expected RECONCILIATION_UNBALANCED ValidationException.');
        } catch (ValidationException) {
            // Expected
        }

        $rec = $banking->reconcile($this->ctx, $bankId, '2026-12-02', '-82000.0000', true);
        $this->assertSame('finalised', $rec->status);
        $this->assertSame('0.0000', DecimalMath::round4((string) $rec->difference));
    }
}
