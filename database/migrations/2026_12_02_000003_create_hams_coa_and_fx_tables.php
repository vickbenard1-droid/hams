<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->string('sequence_type', 50);
            $table->string('prefix', 20);
            $table->unsignedSmallInteger('fiscal_year')->default(0);
            $table->boolean('is_legally_gapless')->default(false);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->unsignedTinyInteger('padding')->default(6);
            $table->timestamps();

            $table->unique(['organisation_id', 'branch_id', 'sequence_type', 'fiscal_year'], 'uq_doc_seq_org_scope');
        });

        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->char('from_currency', 3);
            $table->char('to_currency', 3);
            $table->decimal('rate', 18, 8);
            $table->enum('rate_type', ['spot', 'closing', 'average'])->default('spot');
            $table->date('rate_date');
            $table->string('source', 50)->default('manual');
            $table->timestamps();

            $table->unique(['organisation_id', 'from_currency', 'to_currency', 'rate_type', 'rate_date'], 'uq_fx_org_pair_date');
        });

        Schema::create('account_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->enum('account_type', ['asset', 'liability', 'equity', 'revenue', 'expense']);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('chart_of_accounts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('category_id');
            $table->string('code', 30);
            $table->string('name', 200);
            $table->enum('account_type', ['asset', 'liability', 'equity', 'revenue', 'expense']);
            $table->enum('normal_balance', ['debit', 'credit']);
            $table->string('ifrs_classification', 80);
            $table->enum('cash_flow_category', ['operating', 'investing', 'financing', 'cash_equivalent', 'none'])->default('operating');
            $table->char('currency_code', 3)->nullable();
            $table->boolean('is_control_account')->default(false);
            $table->boolean('allow_manual_posting')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
            $table->index(['tenant_id', 'organisation_id', 'account_type', 'is_active'], 'idx_coa_org_type');
            $table->foreign(['organisation_id', 'category_id'], 'fk_coa_category')
                ->references(['organisation_id', 'id'])->on('account_categories')
                ->restrictOnDelete()->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chart_of_accounts');
        Schema::dropIfExists('account_categories');
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('document_sequences');
    }
};
