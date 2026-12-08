<?php

declare(strict_types=1);

namespace App\Domains\FixedAssets\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;

final class FixedAssetService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
    ) {}

    public function runMonthlyDepreciation(
        ExecutionContext $ctx,
        int $fixedAssetId,
        int $accountingPeriodId,
        string $postingDate,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $fixedAssetId, $accountingPeriodId, $postingDate, $idempotencyKey): object {
            $asset = DB::table('fixed_assets')->where('organisation_id', $orgId)->where('id', $fixedAssetId)->lockForUpdate()->firstOrFail();
            $cat = DB::table('asset_categories')->where('id', $asset->category_id)->firstOrFail();

            $depreciableBase = DecimalMath::sub((string) $asset->acquisition_cost, (string) $asset->residual_value);
            $monthlyDep = DecimalMath::div($depreciableBase, (string) $asset->useful_life_months);
            $accumAfter = DecimalMath::add((string) $asset->accumulated_depreciation, $monthlyDep);
            $nbvAfter = DecimalMath::sub((string) $asset->acquisition_cost, $accumAfter);

            $schedId = DB::table('depreciation_schedules')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'fixed_asset_id' => $asset->id,
                'accounting_period_id' => $accountingPeriodId,
                'depreciation_amount' => $monthlyDep,
                'accumulated_after' => $accumAfter,
                'nbv_after' => $nbvAfter,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('fixed_assets')->where('id', $asset->id)->update([
                'accumulated_depreciation' => $accumAfter,
                'updated_at' => now(),
            ]);

            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $postingDate,
                'description' => "Monthly Depreciation: {$asset->name}",
                'source_type' => 'depreciation_schedules',
                'source_id' => $schedId,
                'posting_component' => 'depreciation',
                'idempotency_key' => $idempotencyKey,
                'lines' => [
                    ['account_id' => (int) $cat->dep_expense_account_id, 'transaction_currency' => 'NGN', 'debit_transaction' => $monthlyDep],
                    ['account_id' => (int) $cat->accum_dep_account_id, 'transaction_currency' => 'NGN', 'credit_transaction' => $monthlyDep],
                ],
            ]);

            return DB::table('depreciation_schedules')->find($schedId);
        });
    }
}
