<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phase 9: Accounts Payable & Procurement
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 40);
            $table->string('name', 200);
            $table->string('tin', 64)->nullable();
            $table->char('currency_code', 3)->default('NGN');
            $table->unsignedBigInteger('payable_account_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('supplier_bills', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('bill_number', 50);
            $table->string('supplier_invoice_ref', 100);
            $table->unsignedBigInteger('supplier_id');
            $table->date('bill_date');
            $table->date('due_date');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('subtotal', 20, 4)->default(0);
            $table->decimal('tax_total', 20, 4)->default(0);
            $table->decimal('wht_total', 20, 4)->default(0);
            $table->decimal('net_payable', 20, 4)->default(0);
            $table->decimal('amount_paid', 20, 4)->default(0);
            $table->decimal('balance_due', 20, 4)->default(0);
            $table->enum('status', ['draft', 'approved', 'posted', 'partially_paid', 'paid', 'void'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'bill_number']);
            $table->unique(['organisation_id', 'id']);
            $table->foreign(['organisation_id', 'supplier_id'], 'fk_sb_supplier')
                ->references(['organisation_id', 'id'])->on('suppliers')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('supplier_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('payment_number', 50);
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('bank_gl_account_id');
            $table->date('payment_date');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('amount', 20, 4);
            $table->enum('status', ['draft', 'approved', 'posted', 'reversed'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'payment_number']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('supplier_payment_id');
            $table->unsignedBigInteger('supplier_bill_id');
            $table->decimal('allocated_amount', 20, 4);
            $table->timestamps();

            $table->unique(['supplier_payment_id', 'supplier_bill_id'], 'uq_pa_pair');
        });

        // Phase 10: Banking & Reconciliation
        Schema::create('bank_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('account_name', 200);
            $table->string('bank_name', 150);
            $table->text('account_number_encrypted');
            $table->char('currency_code', 3)->default('NGN');
            $table->unsignedBigInteger('gl_account_id');
            $table->enum('account_type', ['bank', 'cash', 'petty_cash'])->default('bank');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'gl_account_id']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('bank_transfers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('transfer_number', 50);
            $table->unsignedBigInteger('from_bank_account_id');
            $table->unsignedBigInteger('to_bank_account_id');
            $table->date('transfer_date');
            $table->decimal('amount', 20, 4);
            $table->decimal('fee_amount', 20, 4)->default(0);
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->timestamps();

            $table->unique(['organisation_id', 'transfer_number']);
        });

        Schema::create('bank_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('bank_account_id');
            $table->date('statement_date');
            $table->decimal('statement_ending_balance', 20, 4);
            $table->decimal('book_ending_balance', 20, 4);
            $table->decimal('difference', 20, 4);
            $table->enum('status', ['in_progress', 'finalised'])->default('in_progress');
            $table->unsignedBigInteger('finalised_by')->nullable();
            $table->timestamp('finalised_at')->nullable();
            $table->timestamps();

            $table->foreign(['organisation_id', 'bank_account_id'], 'fk_br_ba')
                ->references(['organisation_id', 'id'])->on('bank_accounts')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('bank_transfers');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_bills');
        Schema::dropIfExists('suppliers');
    }
};
