<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 40);
            $table->string('name', 200);
            $table->string('tin', 64)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('credit_limit', 20, 4)->default(0);
            $table->unsignedBigInteger('receivable_account_id');
            $table->unsignedSmallInteger('payment_terms_days')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('sales_invoices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('invoice_number', 50);
            $table->unsignedBigInteger('customer_id');
            $table->enum('invoice_type', ['standard', 'proforma', 'recurring'])->default('standard');
            $table->date('invoice_date');
            $table->date('due_date');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('subtotal', 20, 4)->default(0);
            $table->decimal('tax_total', 20, 4)->default(0);
            $table->decimal('grand_total', 20, 4)->default(0);
            $table->decimal('amount_paid', 20, 4)->default(0);
            $table->decimal('balance_due', 20, 4)->default(0);
            $table->enum('status', ['draft', 'approved', 'posted', 'partially_paid', 'paid', 'void'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'invoice_number']);
            $table->unique(['organisation_id', 'id']);
            $table->foreign(['organisation_id', 'customer_id'], 'fk_si_customer')
                ->references(['organisation_id', 'id'])->on('customers')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('sales_invoice_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('revenue_account_id');
            $table->string('description', 500);
            $table->decimal('quantity', 18, 4)->default(1);
            $table->decimal('unit_price', 20, 4);
            $table->decimal('discount_amount', 20, 4)->default(0);
            $table->decimal('tax_amount', 20, 4)->default(0);
            $table->decimal('line_total', 20, 4);
            $table->timestamps();

            $table->foreign(['organisation_id', 'sales_invoice_id'], 'fk_sii_si')
                ->references(['organisation_id', 'id'])->on('sales_invoices')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('customer_receipts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('receipt_number', 50);
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('bank_gl_account_id');
            $table->date('receipt_date');
            $table->enum('payment_method', ['bank_transfer', 'card', 'cash', 'cheque', 'paystack', 'stripe'])->default('bank_transfer');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('amount', 20, 4);
            $table->decimal('unallocated_amount', 20, 4)->default(0);
            $table->string('reference', 120)->nullable();
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'receipt_number']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('receipt_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('customer_receipt_id');
            $table->unsignedBigInteger('sales_invoice_id');
            $table->decimal('allocated_amount', 20, 4);
            $table->decimal('fx_gain_loss_functional', 20, 4)->default(0);
            $table->timestamps();

            $table->unique(['customer_receipt_id', 'sales_invoice_id'], 'uq_ra_pair');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_allocations');
        Schema::dropIfExists('customer_receipts');
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('customers');
    }
};
