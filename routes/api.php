<?php

declare(strict_types=1);

use App\Domains\Accounting\Controllers\AccountingConfigController;
use App\Domains\Accounting\Controllers\JournalAndReportController;
use App\Domains\AI\Controllers\AiController;
use App\Domains\Billing\Controllers\BillingController;
use App\Domains\Billing\Middleware\RequireActiveSubscriptionForWrites;
use App\Domains\Consolidation\Controllers\TaxBudgetConsolidationController;
use App\Domains\Identity\Controllers\AuthController;
use App\Domains\Identity\Controllers\GoogleAuthController;
use App\Domains\Inventory\Controllers\OperationsController;
use App\Domains\Payables\Controllers\PayablesAndBankingController;
use App\Domains\Receivables\Controllers\ReceivablesController;
use App\Domains\Tenancy\Controllers\BrandingController;
use App\Domains\Tenancy\Controllers\FirmPortalController;
use App\Domains\Tenancy\Controllers\OrganisationController;
use App\Domains\Tenancy\Controllers\TeamAndAuditController;
use App\Domains\Tenancy\Middleware\ResolveTenantContext;
use App\Domains\Tenancy\Middleware\VerifyOrganisationAccess;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
        Route::post('/reset-password', [AuthController::class, 'resetPassword']);
        Route::get('/google/redirect', [GoogleAuthController::class, 'redirect']);
        Route::get('/google/callback', [GoogleAuthController::class, 'callback']);

        Route::middleware(['auth:sanctum', ResolveTenantContext::class])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::prefix('billing')->group(function (): void {
        Route::get('/plans', [BillingController::class, 'plans']);
        Route::middleware(['auth:sanctum', ResolveTenantContext::class])->post('/checkout', [BillingController::class, 'checkout']);
    });

    Route::get('/branding', [BrandingController::class, 'show']);

    Route::middleware(['auth:sanctum'])->post('/assistant/sonia', [AiController::class, 'askSonia']);

    Route::middleware(['auth:sanctum'])->prefix('admin')->group(function (): void {
        Route::get('/platform-stats', [BillingController::class, 'getPlatformStats']);
        Route::post('/deployment-mode', [BillingController::class, 'setDeploymentMode']);
        Route::patch('/plans/{plan}', [BillingController::class, 'updatePlan']);
        Route::post('/subscriptions/manual-activate', [BillingController::class, 'activateManualSubscription']);
        Route::get('/payment-settings', [BillingController::class, 'getPaymentSettings']);
        Route::post('/payment-settings', [BillingController::class, 'savePaymentSettings']);
        Route::get('/smtp-settings', [BillingController::class, 'getSmtpSettings']);
        Route::post('/smtp-settings', [BillingController::class, 'saveSmtpSettings']);
        Route::get('/oauth-settings', [GoogleAuthController::class, 'getAdminOauthSettings']);
        Route::post('/oauth-settings', [GoogleAuthController::class, 'saveAdminOauthSettings']);
        Route::get('/ai-settings', [AiController::class, 'getAdminAiSettings']);
        Route::post('/ai-settings', [AiController::class, 'saveAdminAiSettings']);
        Route::post('/branding', [BrandingController::class, 'update']);
    });

    Route::post('/webhooks/paystack', [BillingController::class, 'paystackWebhook']);
    Route::post('/webhooks/stripe', [BillingController::class, 'stripeWebhook']);

    Route::middleware(['auth:sanctum', ResolveTenantContext::class, RequireActiveSubscriptionForWrites::class])->prefix('firm')->group(function (): void {
        Route::get('/overview', [FirmPortalController::class, 'overview']);
        Route::post('/register', [FirmPortalController::class, 'registerFirm']);
        Route::post('/{firm}/staff', [FirmPortalController::class, 'inviteStaff']);
        Route::post('/{firm}/delegations/request', [FirmPortalController::class, 'requestDelegation']);
        Route::post('/delegations/{delegation}/respond', [FirmPortalController::class, 'respondDelegation']);
    });

    Route::middleware(['auth:sanctum', ResolveTenantContext::class, RequireActiveSubscriptionForWrites::class])->group(function (): void {
        Route::get('/organisations', [OrganisationController::class, 'index']);
        Route::post('/organisations', [OrganisationController::class, 'store']);
    });

    Route::middleware(['auth:sanctum', VerifyOrganisationAccess::class, RequireActiveSubscriptionForWrites::class])->prefix('organisations/{organisation}')->group(function (): void {
        Route::get('/branches', [OrganisationController::class, 'listBranches']);
        Route::post('/branches', [OrganisationController::class, 'storeBranch']);
        Route::get('/team', [TeamAndAuditController::class, 'listTeam']);
        Route::post('/team', [TeamAndAuditController::class, 'addMember']);
        Route::get('/audit-logs', [TeamAndAuditController::class, 'listAuditLogs']);

        Route::prefix('accounting')->group(function (): void {
            Route::post('/coa/seed-nigeria-ifrs', [AccountingConfigController::class, 'seedNigeriaIfrsCoa']);
            Route::get('/accounts', [AccountingConfigController::class, 'listAccounts']);
            Route::post('/accounts', [AccountingConfigController::class, 'storeAccount']);
            Route::get('/exchange-rates', [AccountingConfigController::class, 'listExchangeRates']);
            Route::post('/exchange-rates', [AccountingConfigController::class, 'storeExchangeRate']);

            Route::get('/financial-years', [JournalAndReportController::class, 'listFinancialYears']);
            Route::post('/financial-years', [JournalAndReportController::class, 'createFinancialYear']);
            Route::patch('/periods/{period}/status', [JournalAndReportController::class, 'updatePeriodStatus']);
            Route::get('/journals', [JournalAndReportController::class, 'listJournals']);
            Route::post('/journals', [JournalAndReportController::class, 'postJournal']);
            Route::post('/journals/bulk-import', [JournalAndReportController::class, 'bulkImportJournals']);
            Route::post('/journals/{journal}/reverse', [JournalAndReportController::class, 'reverseJournal']);
            Route::get('/ledger/{account}', [JournalAndReportController::class, 'ledger']);
            Route::get('/reports/trial-balance', [JournalAndReportController::class, 'trialBalance']);
            Route::get('/reports/income-statement', [JournalAndReportController::class, 'incomeStatement']);
            Route::get('/reports/balance-sheet', [JournalAndReportController::class, 'balanceSheet']);
            Route::get('/reports/{report}/export', [JournalAndReportController::class, 'exportReport']);
        });

        Route::prefix('receivables')->group(function (): void {
            Route::get('/customers', [ReceivablesController::class, 'listCustomers']);
            Route::post('/customers', [ReceivablesController::class, 'storeCustomer']);
            Route::get('/invoices', [ReceivablesController::class, 'listInvoices']);
            Route::post('/invoices', [ReceivablesController::class, 'storeInvoice']);
            Route::post('/invoices/{invoice}/deliver', [ReceivablesController::class, 'deliverInvoice']);
            Route::post('/receipts', [ReceivablesController::class, 'storeReceipt']);
            Route::get('/ageing', [ReceivablesController::class, 'ageingSummary']);
        });

        Route::prefix('payables')->group(function (): void {
            Route::get('/suppliers', [PayablesAndBankingController::class, 'listSuppliers']);
            Route::post('/suppliers', [PayablesAndBankingController::class, 'storeSupplier']);
            Route::get('/bills', [PayablesAndBankingController::class, 'listBills']);
            Route::post('/bills', [PayablesAndBankingController::class, 'storeBill']);
            Route::post('/payments', [PayablesAndBankingController::class, 'payBill']);
        });

        Route::prefix('banking')->group(function (): void {
            Route::post('/accounts', [PayablesAndBankingController::class, 'storeBankAccount']);
            Route::post('/reconciliations', [PayablesAndBankingController::class, 'reconcile']);
        });

        Route::prefix('operations')->group(function (): void {
            Route::get('/inventory', [OperationsController::class, 'listInventory']);
            Route::post('/inventory/products', [OperationsController::class, 'storeProduct']);
            Route::get('/assets', [OperationsController::class, 'listAssets']);
            Route::post('/assets', [OperationsController::class, 'storeAsset']);
            Route::get('/payroll', [OperationsController::class, 'listPayroll']);
            Route::post('/payroll/employees', [OperationsController::class, 'storeEmployee']);
        });

        Route::prefix('governance')->group(function (): void {
            Route::get('/tax-summary', [TaxBudgetConsolidationController::class, 'taxSummary']);
            Route::get('/budgets', [TaxBudgetConsolidationController::class, 'listBudgets']);
            Route::post('/budgets', [TaxBudgetConsolidationController::class, 'storeBudget']);
            Route::get('/consolidation', [TaxBudgetConsolidationController::class, 'listConsolidation']);
            Route::post('/consolidation/groups', [TaxBudgetConsolidationController::class, 'storeConsolidationGroup']);
        });

        Route::prefix('ai')->group(function (): void {
            Route::get('/config', [AiController::class, 'getConfig']);
            Route::post('/config', [AiController::class, 'saveConfig']);
            Route::post('/chat', [AiController::class, 'chat']);
            Route::post('/ocr', [AiController::class, 'ocr']);
            Route::get('/suggestions', [AiController::class, 'listSuggestions']);
            Route::patch('/suggestions/{suggestion}', [AiController::class, 'updateSuggestion']);
        });
    });
});
