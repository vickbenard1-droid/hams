<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\JournalReversalService;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Domains\Tenancy\Context\TenantContextManager;
use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Phase5AccountingEngineTest extends TestCase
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
            'email' => 'engine@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $org = $this->withToken($auth->json('token'))
            ->postJson('/api/v1/organisations', ['legal_name' => 'HAMS Core Engine Ltd'])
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

        foreach (['1000', '1010', '1100', '2100', '4000', '6200'] as $code) {
            $this->accounts[$code] = (int) DB::table('chart_of_accounts')
                ->where('organisation_id', $this->ctx->organisationId)
                ->where('code', $code)
                ->value('id');
        }

        $fyId = DB::table('financial_years')->insertGetId([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'name' => 'FY 2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('accounting_periods')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'financial_year_id' => $fyId,
            'period_number' => 12,
            'is_adjustment_period' => false,
            'name' => 'Dec 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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

    public function test_at01_unbalanced_journal_rejected_and_logged_in_separate_security_tx(): void
    {
        $service = app(JournalPostingService::class);

        try {
            $service->post($this->ctx, [
                'journal_id' => $this->journalId,
                'posting_date' => '2026-12-02',
                'description' => 'Unbalanced test',
                'idempotency_key' => 'at01-unbalanced',
                'lines' => [
                    ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'debit_transaction' => '10000.0000'],
                    ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '9999.9900'],
                ],
            ]);
            $this->fail('Expected ValidationException for unbalanced journal.');
        } catch (ValidationException) {
            // Expected
        }

        $this->assertSame(0, DB::table('journal_entries')->count());
        $this->assertSame(0, DB::table('account_balances')->count());
        $this->assertSame(1, DB::table('security_events')->where('event_type', 'journal.post_rejected')->count());
        $this->assertSame(1, DB::table('audit_outbox')->where('source_table', 'security_events')->count());
    }

    public function test_at02_at03_posted_journal_header_and_lines_are_db_immutable(): void
    {
        $service = app(JournalPostingService::class);
        $je = $service->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-02',
            'description' => 'Sales Invoice #1',
            'idempotency_key' => 'at02-immutable',
            'lines' => [
                ['account_id' => $this->accounts['1100'], 'transaction_currency' => 'NGN', 'debit_transaction' => '107500.0000'],
                ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '100000.0000'],
                ['account_id' => $this->accounts['2100'], 'transaction_currency' => 'NGN', 'credit_transaction' => '7500.0000'],
            ],
        ]);

        // 1. Direct UPDATE on posted header MUST fail via DB trigger
        $this->expectException(QueryException::class);
        DB::table('journal_entries')->where('id', $je->id)->update(['description' => 'Tampered']);
    }

    public function test_at03_cannot_insert_line_into_already_posted_journal(): void
    {
        $service = app(JournalPostingService::class);
        $je = $service->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-02',
            'description' => 'Posted Journal',
            'idempotency_key' => 'at03-no-insert',
            'lines' => [
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'debit_transaction' => '5000.0000'],
                ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '5000.0000'],
            ],
        ]);

        $this->expectException(QueryException::class);
        DB::table('journal_entry_lines')->insert([
            'tenant_id' => $this->ctx->tenantId,
            'organisation_id' => $this->ctx->organisationId,
            'journal_entry_id' => $je->id,
            'line_number' => 3,
            'account_id' => $this->accounts['6200'],
            'transaction_currency' => 'NGN',
            'exchange_rate' => '1.00000000',
            'debit_transaction' => '100.0000',
            'credit_transaction' => '0.0000',
            'debit_functional' => '100.0000',
            'credit_functional' => '0.0000',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_at04_mixed_currency_transfer_and_fx_subledger_reconciliation(): void
    {
        $service = app(JournalPostingService::class);
        $service->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-02',
            'description' => 'USD 1,000 to NGN Bank @ 1,520 + USD 10 fee',
            'idempotency_key' => 'at04-mixed-fx',
            'lines' => [
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'exchange_rate' => '1', 'debit_transaction' => '1504800.0000'],
                ['account_id' => $this->accounts['6200'], 'transaction_currency' => 'USD', 'exchange_rate' => '1520', 'debit_transaction' => '10.0000'],
                ['account_id' => $this->accounts['1010'], 'transaction_currency' => 'USD', 'exchange_rate' => '1520', 'credit_transaction' => '1000.0000'],
            ],
        ]);

        // Verify FX subledger reconciles exactly to GL account_balances for USD Bank (1010)
        $glSigned = \App\Support\Money\DecimalMath::round4((string) DB::table('account_balances')->where('account_id', $this->accounts['1010'])->value('signed_closing_functional'));
        $fxSigned = \App\Support\Money\DecimalMath::round4((string) DB::table('foreign_currency_balances')->where('account_id', $this->accounts['1010'])->value('signed_functional_equivalent'));
        $this->assertSame('-1520000.0000', $glSigned);
        $this->assertSame($glSigned, $fxSigned);
    }

    public function test_at07_at08_reversal_and_idempotency(): void
    {
        $posting = app(JournalPostingService::class);
        $reversing = app(JournalReversalService::class);

        $first = $posting->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-02',
            'description' => 'Idempotent entry',
            'idempotency_key' => 'at08-idem',
            'lines' => [
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'debit_transaction' => '25000.0000'],
                ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '25000.0000'],
            ],
        ]);

        // Duplicate idempotency key returns same journal without doubling balances
        $duplicate = $posting->post($this->ctx, [
            'journal_id' => $this->journalId,
            'posting_date' => '2026-12-02',
            'description' => 'Idempotent entry',
            'idempotency_key' => 'at08-idem',
            'lines' => [
                ['account_id' => $this->accounts['1000'], 'transaction_currency' => 'NGN', 'debit_transaction' => '25000.0000'],
                ['account_id' => $this->accounts['4000'], 'transaction_currency' => 'NGN', 'credit_transaction' => '25000.0000'],
            ],
        ]);
        $this->assertSame($first->id, $duplicate->id);

        // Reverse journal -> net GL balance becomes 0.0000
        $reversing->reverse($this->ctx, $first->id, '2026-12-02', 'Posted in error', 'at07-rev-1');
        $netCash = \App\Support\Money\DecimalMath::round4((string) DB::table('account_balances')->where('account_id', $this->accounts['1000'])->value('signed_closing_functional'));
        $this->assertSame('0.0000', $netCash);

        // Second reversal MUST be rejected
        $this->expectException(ValidationException::class);
        $reversing->reverse($this->ctx, $first->id, '2026-12-02', 'Duplicate reverse', 'at07-rev-2');
    }
}
