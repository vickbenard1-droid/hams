<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organisations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->string('legal_name', 255);
            $table->string('trading_name', 255)->nullable();
            $table->string('tin', 64)->nullable();
            $table->string('rc_number', 64)->nullable();
            $table->char('functional_currency', 3)->default('NGN');
            $table->char('country_code', 2)->default('NG');
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            $table->enum('accounting_basis', ['accrual', 'cash'])->default('accrual');
            $table->enum('inventory_valuation_method', ['fifo', 'weighted_average'])->default('fifo');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'legal_name']);
            $table->index(['tenant_id', 'is_active']);
        });

        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->boolean('is_head_office')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('departments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->unsignedBigInteger('manager_user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('cost_centres', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->string('name', 100);
            $table->string('guard_name', 50)->default('sanctum');
            $table->enum('scope', ['platform', 'tenant', 'organisation', 'branch'])->default('organisation');
            $table->timestamps();

            $table->unique(['tenant_id', 'name', 'guard_name']);
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('guard_name', 50)->default('sanctum');
            $table->timestamps();

            $table->unique(['name', 'guard_name']);
        });

        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('organisation_users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('user_id');
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->enum('status', ['active', 'invited', 'suspended'])->default('active');
            $table->timestamps();

            $table->unique(['organisation_id', 'user_id']);
        });

        // Accounting Firm & Cross-Tenant Client Delegation (V3.2)
        Schema::create('accounting_firms', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('firm_name', 255);
            $table->string('license_number', 100)->nullable();
            $table->char('country_code', 2)->default('NG');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('firm_staff', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('firm_id')->constrained('accounting_firms')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->enum('firm_role', ['owner', 'admin', 'partner', 'manager', 'associate', 'auditor']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['firm_id', 'user_id']);
        });

        Schema::create('firm_engagements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('firm_id')->constrained('accounting_firms')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('client_tenant_id')->constrained('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->uuid('client_organisation_uuid');
            $table->string('engagement_number', 50);
            $table->text('scope_summary');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->enum('status', ['draft', 'active', 'completed', 'terminated'])->default('draft');
            $table->timestamps();

            $table->unique(['firm_id', 'engagement_number']);
        });

        Schema::create('client_delegations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('firm_id')->constrained('accounting_firms')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('engagement_id')->constrained('firm_engagements')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('client_tenant_id')->constrained('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->uuid('client_organisation_uuid');
            $table->foreignId('consented_by_user_id')->constrained('users')->restrictOnDelete()->cascadeOnUpdate();
            $table->timestamp('consented_at');
            $table->string('consent_ip', 45);
            $table->json('permitted_modules');
            $table->boolean('can_post_journals')->default(false);
            $table->boolean('can_approve_payments')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by_user_id')->nullable();
            $table->enum('status', ['pending', 'active', 'expired', 'revoked'])->default('pending');
            $table->timestamps();

            $table->unique(['firm_id', 'engagement_id']);
            $table->index(['client_tenant_id', 'client_organisation_uuid', 'status', 'expires_at'], 'idx_cd_lookup');
        });

        Schema::create('client_staff_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delegation_id')->constrained('client_delegations')->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('firm_staff_id')->constrained('firm_staff')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('assigned_role_name', 100);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['delegation_id', 'firm_staff_id']);
        });

        Schema::create('client_access_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('delegation_id');
            $table->unsignedBigInteger('firm_id');
            $table->unsignedBigInteger('user_id');
            $table->string('action', 120);
            $table->string('ip_address', 45);
            $table->timestamp('accessed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_access_logs');
        Schema::dropIfExists('client_staff_assignments');
        Schema::dropIfExists('client_delegations');
        Schema::dropIfExists('firm_engagements');
        Schema::dropIfExists('firm_staff');
        Schema::dropIfExists('accounting_firms');
        Schema::dropIfExists('organisation_users');
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('cost_centres');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('organisations');
    }
};
