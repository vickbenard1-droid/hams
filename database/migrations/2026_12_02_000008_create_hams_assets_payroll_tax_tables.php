<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phase 13: Fixed Assets (IAS 16 Accounting vs Separate Tax Capital Allowances)
        Schema::create('asset_categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedBigInteger('asset_account_id');
            $table->unsignedBigInteger('accum_dep_account_id');
            $table->unsignedBigInteger('dep_expense_account_id');
            $table->unsignedInteger('default_useful_life_months')->default(60);
            $table->enum('default_method', ['straight_line', 'reducing_balance'])->default('straight_line');
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('fixed_assets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('category_id');
            $table->string('asset_code', 50);
            $table->string('name', 200);
            $table->date('acquisition_date');
            $table->decimal('acquisition_cost', 20, 4);
            $table->decimal('residual_value', 20, 4)->default(0);
            $table->unsignedInteger('useful_life_months');
            $table->enum('depreciation_method', ['straight_line', 'reducing_balance'])->default('straight_line');
            $table->decimal('accumulated_depreciation', 20, 4)->default(0);
            $table->enum('status', ['active', 'fully_depreciated', 'disposed', 'impaired'])->default('active');
            $table->timestamps();

            $table->unique(['organisation_id', 'asset_code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('depreciation_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('fixed_asset_id');
            $table->unsignedBigInteger('accounting_period_id');
            $table->decimal('depreciation_amount', 20, 4);
            $table->decimal('accumulated_after', 20, 4);
            $table->decimal('nbv_after', 20, 4);
            $table->enum('status', ['scheduled', 'posted'])->default('scheduled');
            $table->timestamps();

            $table->unique(['fixed_asset_id', 'accounting_period_id'], 'uq_dep_asset_period');
        });

        Schema::create('tax_capital_allowance_schedules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('fixed_asset_id');
            $table->unsignedSmallInteger('tax_year');
            $table->decimal('initial_allowance', 20, 4)->default(0);
            $table->decimal('annual_allowance', 20, 4)->default(0);
            $table->decimal('tax_written_down_value', 20, 4);
            $table->timestamps();

            $table->unique(['fixed_asset_id', 'tax_year'], 'uq_tca_asset_year');
        });

        Schema::create('asset_disposals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('fixed_asset_id')->unique();
            $table->date('disposal_date');
            $table->decimal('disposal_proceeds', 20, 4)->default(0);
            $table->decimal('carrying_amount_at_disposal', 20, 4);
            $table->decimal('gain_loss_amount', 20, 4);
            $table->enum('status', ['draft', 'posted'])->default('posted');
            $table->timestamps();
        });

        // Phase 14 & 15: Payroll & Configurable Tax Rules
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('employee_code', 40);
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->string('email', 255);
            $table->decimal('monthly_gross', 20, 4);
            $table->decimal('monthly_pensionable_bht', 20, 4);
            $table->decimal('annual_rent_declared', 20, 4)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'employee_code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('run_number', 50);
            $table->unsignedBigInteger('accounting_period_id');
            $table->date('pay_date');
            $table->decimal('total_gross', 20, 4);
            $table->decimal('total_paye', 20, 4);
            $table->decimal('total_employee_pension', 20, 4);
            $table->decimal('total_employer_pension', 20, 4);
            $table->decimal('total_net', 20, 4);
            $table->enum('status', ['draft', 'approved', 'posted', 'paid'])->default('posted');
            $table->timestamps();

            $table->unique(['organisation_id', 'run_number']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('payslips', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('payroll_run_id');
            $table->unsignedBigInteger('employee_id');
            $table->decimal('gross_pay', 20, 4);
            $table->decimal('paye_tax', 20, 4);
            $table->decimal('employee_pension', 20, 4);
            $table->decimal('employer_pension', 20, 4);
            $table->decimal('net_pay', 20, 4);
            $table->timestamps();

            $table->unique(['payroll_run_id', 'employee_id'], 'uq_payslip_run_emp');
        });

        Schema::create('tax_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->char('jurisdiction_code', 2)->default('NG');
            $table->enum('tax_type', ['vat', 'gst', 'sales_tax', 'wht', 'cit', 'paye', 'pension', 'dev_levy']);
            $table->string('code', 50);
            $table->string('legal_source', 255);
            $table->string('statutory_section', 120)->default('Pending CITN verification');
            $table->decimal('rate', 8, 4)->default(0);
            $table->decimal('threshold_amount', 20, 4)->default(0);
            $table->unsignedBigInteger('gl_account_id');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->enum('validation_status', ['draft', 'statute_referenced', 'citn_verified'])->default('statute_referenced');
            $table->timestamps();

            $table->unique(['organisation_id', 'code', 'effective_from'], 'uq_tr_org_code_eff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rules');
        Schema::dropIfExists('payslips');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('asset_disposals');
        Schema::dropIfExists('tax_capital_allowance_schedules');
        Schema::dropIfExists('depreciation_schedules');
        Schema::dropIfExists('fixed_assets');
        Schema::dropIfExists('asset_categories');
    }
};
