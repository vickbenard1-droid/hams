<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phase 16: Budgeting & Group Consolidation
        Schema::create('budgets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('financial_year_id');
            $table->unsignedBigInteger('department_id')->default(0);
            $table->string('name', 150);
            $table->enum('status', ['draft', 'approved', 'locked'])->default('draft');
            $table->timestamps();
        });

        Schema::create('budget_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('budget_id');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('accounting_period_id');
            $table->decimal('budgeted_amount', 20, 4);
            $table->timestamps();

            $table->unique(['budget_id', 'account_id', 'accounting_period_id'], 'uq_bl_scope');
        });

        Schema::create('consolidation_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('name', 200);
            $table->char('presentation_currency', 3)->default('NGN');
            $table->uuid('parent_organisation_uuid');
            $table->timestamps();
        });

        Schema::create('consolidation_entities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('entity_organisation_id');
            $table->uuid('entity_organisation_uuid');
            $table->enum('relationship_type', ['parent', 'subsidiary', 'joint_operation', 'joint_venture', 'associate']);
            $table->decimal('ownership_percentage', 5, 2);
            $table->decimal('nci_percentage', 5, 2)->default(0);
            $table->enum('accounting_method', ['full_consolidation', 'proportionate_share', 'equity_method']);
            $table->timestamps();

            $table->unique(['group_id', 'entity_organisation_uuid'], 'uq_ce_group_org');
        });

        Schema::create('consolidation_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('group_id');
            $table->unsignedInteger('run_version')->default(1);
            $table->date('period_end_date');
            $table->char('presentation_currency', 3)->default('NGN');
            $table->enum('status', ['extracting', 'eliminating', 'finalised', 'archived'])->default('finalised');
            $table->timestamps();

            $table->unique(['group_id', 'period_end_date', 'run_version'], 'uq_cr_ver');
        });

        Schema::create('consolidation_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('consolidation_run_id');
            $table->uuid('entity_organisation_uuid');
            $table->char('source_tb_sha256', 64);
            $table->decimal('ownership_percentage', 5, 2);
            $table->decimal('nci_percentage', 5, 2);
            $table->json('tb_payload_json');
            $table->timestamp('extracted_at');
            $table->timestamps();

            $table->unique(['consolidation_run_id', 'entity_organisation_uuid'], 'uq_cs_run_org');
        });

        Schema::create('consolidation_eliminations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('consolidation_run_id');
            $table->string('account_code', 30);
            $table->enum('elimination_type', ['receivable_payable', 'revenue_expense', 'dividend', 'unrealised_profit', 'goodwill']);
            $table->decimal('debit_presentation', 20, 4)->default(0);
            $table->decimal('credit_presentation', 20, 4)->default(0);
            $table->string('reason', 300);
            $table->timestamps();
        });

        // Phase 19: BYOK AI Advisory (OpenAI & Google Gemini)
        Schema::create('ai_configurations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->enum('provider', ['openai', 'gemini']);
            $table->string('model_name', 80);
            $table->text('api_key_encrypted');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'provider']);
        });

        Schema::create('ai_suggestions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->enum('suggestion_type', ['expense_category', 'ocr_invoice', 'bank_match', 'anomaly', 'variance_summary']);
            $table->json('payload');
            $table->boolean('ai_generated')->default(true);
            $table->enum('status', ['pending', 'accepted_as_draft', 'dismissed'])->default('pending');
            $table->timestamps();
        });

        // Phase 20: SaaS Subscriptions & Metering
        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 120);
            $table->enum('billing_cycle', ['monthly', 'annual'])->default('monthly');
            $table->char('currency_code', 3)->default('NGN');
            $table->decimal('price', 20, 4);
            $table->unsignedSmallInteger('trial_days')->default(14);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $table->string('feature_key', 80);
            $table->bigInteger('limit_value')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->unique(['plan_id', 'feature_key']);
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->enum('status', ['trialing', 'active', 'past_due', 'cancelled', 'suspended'])->default('active');
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->enum('gateway', ['paystack', 'stripe', 'manual'])->default('paystack');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plan_features');
        Schema::dropIfExists('subscription_plans');
        Schema::dropIfExists('ai_suggestions');
        Schema::dropIfExists('ai_configurations');
        Schema::dropIfExists('consolidation_eliminations');
        Schema::dropIfExists('consolidation_snapshots');
        Schema::dropIfExists('consolidation_runs');
        Schema::dropIfExists('consolidation_entities');
        Schema::dropIfExists('consolidation_groups');
        Schema::dropIfExists('budget_lines');
        Schema::dropIfExists('budgets');
    }
};
