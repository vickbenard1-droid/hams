<?php

declare(strict_types=1);

namespace App\Domains\Inventory\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InventoryValuationService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
    ) {}

    public function receiveStock(
        ExecutionContext $ctx,
        int $productId,
        int $warehouseId,
        string $date,
        string $quantity,
        string $unitCost,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $productId, $warehouseId, $date, $quantity, $unitCost, $idempotencyKey): object {
            $product = DB::table('products')->where('organisation_id', $orgId)->where('id', $productId)->firstOrFail();
            $qty = DecimalMath::round4($quantity);
            $cost = DecimalMath::round4($unitCost);
            $totalCost = DecimalMath::mul($qty, $cost);

            $movementId = DB::table('stock_movements')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'movement_type' => 'grn',
                'movement_date' => $date,
                'quantity' => $qty,
                'unit_cost' => $cost,
                'total_cost' => $totalCost,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('inventory_cost_layers')->insert([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'source_movement_id' => $movementId,
                'received_date' => $date,
                'unit_cost' => $cost,
                'qty_received' => $qty,
                'qty_remaining' => $qty,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $grniId = (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '2050')->value('id');
            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $date,
                'description' => "Inventory Receipt (GRN): {$product->name}",
                'source_type' => 'stock_movements',
                'source_id' => $movementId,
                'posting_component' => 'inventory_receipt',
                'idempotency_key' => $idempotencyKey,
                'lines' => [
                    ['account_id' => (int) $product->inventory_account_id, 'transaction_currency' => 'NGN', 'debit_transaction' => $totalCost],
                    ['account_id' => $grniId, 'transaction_currency' => 'NGN', 'credit_transaction' => $totalCost],
                ],
            ]);

            return DB::table('stock_movements')->find($movementId);
        });
    }

    /**
     * Issues stock using strict FIFO cost-layer depletion and posts exact COGS to GL.
     */
    public function issueStockFifo(
        ExecutionContext $ctx,
        int $productId,
        int $warehouseId,
        string $date,
        string $quantityToIssue,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $productId, $warehouseId, $date, $quantityToIssue, $idempotencyKey): object {
            $product = DB::table('products')->where('organisation_id', $orgId)->where('id', $productId)->firstOrFail();
            $remainingToIssue = DecimalMath::round4($quantityToIssue);

            $layers = DB::table('inventory_cost_layers')
                ->where('organisation_id', $orgId)
                ->where('product_id', $productId)
                ->where('warehouse_id', $warehouseId)
                ->where('qty_remaining', '>', 0)
                ->orderBy('received_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $totalCogs = '0.0000';
            $consumptions = [];

            foreach ($layers as $layer) {
                if (DecimalMath::of($remainingToIssue)->isZero()) {
                    break;
                }

                $layerAvail = DecimalMath::round4((string) $layer->qty_remaining);
                $take = DecimalMath::of($remainingToIssue)->isLessThanOrEqualTo(DecimalMath::of($layerAvail))
                    ? $remainingToIssue
                    : $layerAvail;

                $layerCost = DecimalMath::mul($take, (string) $layer->unit_cost);
                $totalCogs = DecimalMath::add($totalCogs, $layerCost);

                DB::table('inventory_cost_layers')->where('id', $layer->id)->update([
                    'qty_remaining' => DecimalMath::sub($layerAvail, $take),
                    'updated_at' => now(),
                ]);

                $consumptions[] = [
                    'cost_layer_id' => $layer->id,
                    'qty_consumed' => $take,
                    'total_cost' => $layerCost,
                ];

                $remainingToIssue = DecimalMath::sub($remainingToIssue, $take);
            }

            if (DecimalMath::of($remainingToIssue)->isPositive()) {
                throw ValidationException::withMessages(['quantity' => ['INSUFFICIENT_STOCK: Not enough inventory in FIFO layers.']]);
            }

            $avgUnitCost = DecimalMath::div($totalCogs, DecimalMath::round4($quantityToIssue));

            $movementId = DB::table('stock_movements')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'movement_type' => 'sale',
                'movement_date' => $date,
                'quantity' => DecimalMath::round4($quantityToIssue),
                'unit_cost' => $avgUnitCost,
                'total_cost' => $totalCogs,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($consumptions as $c) {
                DB::table('inventory_cost_consumptions')->insert(array_merge($c, [
                    'tenant_id' => $ctx->tenantId,
                    'organisation_id' => $orgId,
                    'issue_movement_id' => $movementId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }

            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $date,
                'description' => "COGS (FIFO): {$product->name}",
                'source_type' => 'stock_movements',
                'source_id' => $movementId,
                'posting_component' => 'cogs',
                'idempotency_key' => $idempotencyKey,
                'lines' => [
                    ['account_id' => (int) $product->cogs_account_id, 'transaction_currency' => 'NGN', 'debit_transaction' => $totalCogs],
                    ['account_id' => (int) $product->inventory_account_id, 'transaction_currency' => 'NGN', 'credit_transaction' => $totalCogs],
                ],
            ]);

            return DB::table('stock_movements')->find($movementId);
        });
    }

    /**
     * Reconciles FIFO subledger remaining value against GL Inventory Asset (1200).
     *
     * @return array<string, mixed>
     */
    public function verifyInventoryToLedgerParity(int $organisationId, int $inventoryGlAccountId): array
    {
        $layers = DB::table('inventory_cost_layers')
            ->where('organisation_id', $organisationId)
            ->where('qty_remaining', '>', 0)
            ->get();

        $subledgerValue = '0.0000';
        foreach ($layers as $l) {
            $subledgerValue = DecimalMath::add($subledgerValue, DecimalMath::mul((string) $l->qty_remaining, (string) $l->unit_cost));
        }

        $glRows = DB::table('account_balances')
            ->where('organisation_id', $organisationId)
            ->where('account_id', $inventoryGlAccountId)
            ->pluck('signed_closing_functional');

        $glValue = '0.0000';
        foreach ($glRows as $r) {
            $glValue = DecimalMath::add($glValue, (string) $r);
        }

        return [
            'subledger_fifo_value' => $subledgerValue,
            'gl_inventory_value' => $glValue,
            'variance' => DecimalMath::sub($subledgerValue, $glValue),
            'is_reconciled' => $subledgerValue === $glValue,
        ];
    }
}
