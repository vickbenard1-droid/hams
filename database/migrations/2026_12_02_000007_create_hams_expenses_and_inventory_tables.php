<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phase 11: Expense Management
        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedBigInteger('expense_account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('expense_number', 50);
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('bank_gl_account_id');
            $table->date('expense_date');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('amount', 20, 4);
            $table->decimal('tax_amount', 20, 4)->default(0);
            $table->decimal('total_amount', 20, 4);
            $table->enum('status', ['draft', 'approved', 'posted', 'reversed'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'expense_number']);
        });

        // Phase 12: Inventory Management (FIFO Cost Layers & Weighted Average)
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('category_id');
            $table->string('sku', 60);
            $table->string('name', 200);
            $table->enum('product_type', ['inventory', 'non_inventory', 'service'])->default('inventory');
            $table->unsignedBigInteger('inventory_account_id')->nullable();
            $table->unsignedBigInteger('cogs_account_id')->nullable();
            $table->unsignedBigInteger('revenue_account_id');
            $table->decimal('weighted_avg_cost', 20, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'sku']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->enum('movement_type', ['grn', 'sale', 'transfer_in', 'transfer_out', 'adjustment_in', 'adjustment_out', 'write_off']);
            $table->date('movement_date');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 20, 4);
            $table->decimal('total_cost', 20, 4);
            $table->string('reference', 120)->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('inventory_cost_layers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('source_movement_id');
            $table->date('received_date');
            $table->decimal('unit_cost', 20, 4);
            $table->decimal('qty_received', 18, 4);
            $table->decimal('qty_remaining', 18, 4);
            $table->timestamps();

            $table->index(['organisation_id', 'product_id', 'warehouse_id', 'received_date', 'id'], 'idx_icl_fifo');
        });

        Schema::create('inventory_cost_consumptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('issue_movement_id');
            $table->unsignedBigInteger('cost_layer_id');
            $table->decimal('qty_consumed', 18, 4);
            $table->decimal('total_cost', 20, 4);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_cost_consumptions');
        Schema::dropIfExists('inventory_cost_layers');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('products');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('expense_categories');
    }
};
