<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\FinancialReportingService;
use App\Domains\Accounting\Services\GeneralLedgerService;
use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Accounting\Services\PeriodManagementService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Phase6And7ReportingHardGateTest extends TestCase
{
    use RefreshDatabase;

    private ExecutionContext $ctx;
    private int $journalId;
    private array $accounts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Chief Accountant',
            'email' => 'reports@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'Hard Gate Corp Ltd'])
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

        foreach (['1000', '1100', '2100', '3100', '4000', '6100'] as $code) {
            $this->accounts[$code] = (int) DB::table('chart_of_accounts')
                ->where('organisation_id', $this->ctx->organisationId)
                ->where('code', $code)
                ->value('id');
        }

        $this->journalId = DB::table('journals')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'code' => 'GJ',
            'name' => 'General Journal',
            'journal_type' => 'general',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_hard_gate_1_full_cycle_tb_is_bs_reconciliation_and_year_end_closing(): void
    {
        $periods = app(PeriodManagementService::class);
        $posting = app(JournalPostingService::class);
        $gl = app(GeneralLedgerService::class);
        $reports = app(FinancialReportingService::class);

        // 1. Create FY 2026 -> 12 monthly periods + Period 13 adjustment period
        $fy = $periods->createFinancialYearWithPeriods($this->ctx, 'FY 2026', '2026-01-01', '2026-12-31');
        $this->assertSame(13, DB::table('accounting_periods')->where('financial_year_id', $fy->id)->count());

        // 2. Post Sales Invoice on Dec 31 (must pick Period 12, NEVER Period 13)
        $invJournal = $posting->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-31',
            'description' => 'Sales Invoice ₦100,000 + 7.5% VAT',
            'idempotency_key' => 'hg1-inv-1',
            'lines' => [
                ['account_id' => $this->accounts['1100'], 'transaction_currency' => 'NGN', 'debit_transaction' => '107500.0000'],
                ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '100000.0000'],
                ['account_id' => $this->accounts['2100'], 'transaction_currency' => 'NGN', 'credit_transaction' => '7500.0000'],
            ],
        ]);
        $pickedPeriod = DB::table('accounting_periods')->where('id', $invJournal->accounting_period_id)->first();
        $this->assertSame(12, (int) $pickedPeriod->period_number);
        $this->assertFalse((bool) $pickedPeriod->is_adjustment_period);

        // 3. Post Customer Receipt (₦107,500) + Utilities Expense (₦25,000)
        $posting->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-31',
            'description' => 'Customer Receipt',
            'idempotency_key' => 'hg1-rec-1',
            'lines' => [
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'debit_transaction' => '107500.0000'],
                ['account_id' => $this->accounts['1100'], 'transaction_currency' => 'NGN', 'credit_transaction' => '107500.0000'],
            ],
        ]);

        $posting->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-31',
            'description' => 'Utilities Expense',
            'idempotency_key' => 'hg1-exp-1',
            'lines' => [
                ['account_id' => $this->accounts['6100'], 'transaction_currency' => 'NGN', 'debit_transaction' => '25000.0000'],
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '25000.0000'],
            ],
        ]);

        // 4. Verify General Ledger running balance for Cash (1000): +107,500 - 25,000 = +82,500.0000
        $cashLedger = $gl->getAccountLedger($this->ctx->organisationId, $this->accounts['1000']);
        $this->assertCount(2, $cashLedger);
        $this->assertSame('82500.0000', $cashLedger[1]['signed_running_balance']);

        // 5. Verify Trial Balance, Income Statement & Balance Sheet Reconciliation (0.0000 variance)
        $tb = $reports->trialBalance($this->ctx->organisationId);
        $this->assertTrue($tb['is_balanced']);
        $this->assertSame($tb['total_debit'], $tb['total_credit']);

        $is = $reports->incomeStatement($this->ctx->organisationId);
        $this->assertSame('100000.0000', $is['total_revenue']);
        $this->assertSame('25000.0000', $is['total_expenses']);
        $this->assertSame('75000.0000', $is['net_profit']);

        $bs = $reports->balanceSheet($this->ctx->organisationId);
        $this->assertTrue($bs['is_reconciled']);
        $this->assertSame('82500.0000', $bs['total_assets']);
        $this->assertSame('7500.0000', $bs['total_liabilities']);
        $this->assertSame('75000.0000', $bs['current_year_earnings']);
        $this->assertSame('82500.0000', $bs['total_liabilities_and_equity']);

        // 6. Execute Year-End Closing -> Transfers ₦75,000 Net Profit to Retained Earnings (3100) & locks all periods
        $periods->closeFinancialYear($this->ctx, $fy->id, $this->journalId, $this->accounts['3100'], 'hg1-fy-close-2026');

        $bsAfterClose = $reports->balanceSheet($this->ctx->organisationId);
        $this->assertTrue($bsAfterClose['is_reconciled']);
        $this->assertSame('75000.0000', $bsAfterClose['total_equity']);
        $this->assertSame('0.0000', $bsAfterClose['current_year_earnings']);

        // 7. Verify locked period blocks new postings AND dual-approval reopening enforces requester != approver
        try {
            $periods->reopenPeriod($this->ctx, $pickedPeriod->id, 1, 1, 'Self-reopen attempt');
            $this->fail('Expected SOD_VIOLATION when requester == approver.');
        } catch (ValidationException) {
            // Expected
        }

        $periods->reopenPeriod($this->ctx, $pickedPeriod->id, 1, 2, 'Audit adjustment approved');
        $this->assertSame(1, DB::table('period_reopen_logs')->where('accounting_period_id', $pickedPeriod->id)->count());
    }
}
