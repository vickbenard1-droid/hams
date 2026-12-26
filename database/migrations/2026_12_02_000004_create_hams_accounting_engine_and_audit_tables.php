<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_years', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('name', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->unsignedBigInteger('closing_journal_entry_id')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'start_date', 'end_date']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('accounting_periods', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('financial_year_id');
            $table->unsignedTinyInteger('period_number');
            $table->boolean('is_adjustment_period')->default(false);
            $table->string('name', 50);
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'soft_closed', 'locked'])->default('open');
            $table->unsignedBigInteger('locked_by')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'financial_year_id', 'period_number'], 'uq_ap_org_fy_num');
            $table->unique(['organisation_id', 'id']);
            $table->foreign(['organisation_id', 'financial_year_id'], 'fk_ap_fy')
                ->references(['organisation_id', 'id'])->on('financial_years')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('period_reopen_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('accounting_period_id');
            $table->enum('previous_status', ['soft_closed', 'locked']);
            $table->enum('new_status', ['open', 'soft_closed']);
            $table->unsignedBigInteger('requested_by');
            $table->timestamp('requested_at');
            $table->unsignedBigInteger('approved_by');
            $table->timestamp('approved_at');
            $table->unsignedBigInteger('second_approved_by')->nullable();
            $table->timestamp('second_approved_at')->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('audit_log_id');
            $table->timestamp('reopened_at');

            $table->foreign(['organisation_id', 'accounting_period_id'], 'fk_prl_ap')
                ->references(['organisation_id', 'id'])->on('accounting_periods')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('journals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('code', 20);
            $table->string('name', 100);
            $table->enum('journal_type', ['general', 'sales', 'purchase', 'cash_receipt', 'cash_payment', 'payroll', 'asset', 'inventory', 'fx']);
            $table->timestamps();

            $table->unique(['organisation_id', 'code']);
            $table->unique(['organisation_id', 'id']);
        });

        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->unsignedBigInteger('financial_year_id');
            $table->unsignedBigInteger('accounting_period_id');
            $table->unsignedBigInteger('journal_id');
            $table->string('journal_number', 50);
            $table->enum('entry_type', ['standard', 'reversal', 'adjustment', 'revaluation', 'closing', 'opening'])->default('standard');
            $table->date('transaction_date');
            $table->date('posting_date');
            $table->string('reference', 120)->nullable();
            $table->text('description');
            $table->char('functional_currency', 3);
            $table->decimal('total_debit_functional', 20, 4)->default(0);
            $table->decimal('total_credit_functional', 20, 4)->default(0);
            $table->enum('status', ['draft', 'submitted', 'approved', 'posted'])->default('draft');
            $table->unsignedBigInteger('reverses_journal_entry_id')->nullable()->unique();
            $table->string('reversal_reason', 500)->nullable();
            $table->string('idempotency_key', 128);
            $table->unsignedBigInteger('delegation_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'id']);
            $table->unique(['organisation_id', 'journal_number']);
            $table->unique(['organisation_id', 'idempotency_key']);
            $table->index(['tenant_id', 'organisation_id', 'posting_date', 'status'], 'idx_je_org_date_status');
        });

        Schema::create('journal_entry_lines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedInteger('line_number');
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->unsignedBigInteger('cost_centre_id')->default(0);
            $table->unsignedBigInteger('tax_rule_id')->nullable();
            $table->string('contact_type', 30)->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('description', 500)->nullable();
            $table->char('transaction_currency', 3);
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->decimal('debit_transaction', 20, 4)->default(0);
            $table->decimal('credit_transaction', 20, 4)->default(0);
            $table->decimal('debit_functional', 20, 4)->default(0);
            $table->decimal('credit_functional', 20, 4)->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'organisation_id', 'account_id', 'journal_entry_id'], 'idx_jel_org_acc');
            $table->foreign(['organisation_id', 'journal_entry_id'], 'fk_jel_je')
                ->references(['organisation_id', 'id'])->on('journal_entries')
                ->restrictOnDelete()->cascadeOnUpdate();
            $table->foreign(['organisation_id', 'account_id'], 'fk_jel_coa')
                ->references(['organisation_id', 'id'])->on('chart_of_accounts')
                ->restrictOnDelete()->cascadeOnUpdate();
        });

        Schema::create('journal_source_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('source_type', 80);
            $table->unsignedBigInteger('source_id');
            $table->string('posting_component', 60);
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedSmallInteger('attempt_number')->default(1);
            $table->string('idempotency_key', 128);
            $table->timestamps();

            $table->unique(['organisation_id', 'idempotency_key']);
            $table->index(['organisation_id', 'source_type', 'source_id'], 'idx_jsl_source');
        });

        Schema::create('journal_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('original_journal_entry_id');
            $table->unsignedBigInteger('corrective_journal_entry_id');
            $table->enum('adjustment_type', ['full_reversal', 'partial_adjustment', 'reclassification']);
            $table->string('reason', 500);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();

            $table->unique(['original_journal_entry_id', 'corrective_journal_entry_id'], 'uq_ja_pair');
        });

        Schema::create('account_balances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('accounting_period_id');
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->decimal('opening_debit', 20, 4)->default(0);
            $table->decimal('opening_credit', 20, 4)->default(0);
            $table->decimal('period_debit', 20, 4)->default(0);
            $table->decimal('period_credit', 20, 4)->default(0);
            $table->decimal('closing_debit', 20, 4)->default(0);
            $table->decimal('closing_credit', 20, 4)->default(0);
            $table->decimal('signed_closing_functional', 20, 4)->default(0);
            $table->timestamps();

            $table->unique(['organisation_id', 'account_id', 'accounting_period_id', 'branch_id'], 'uq_ab_org_acc_ap_br');
        });

        Schema::create('foreign_currency_balances', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreignId('organisation_id')->constrained('organisations')->restrictOnDelete()->cascadeOnUpdate();
            $table->unsignedBigInteger('account_id');
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('accounting_period_id');
            $table->unsignedBigInteger('branch_id')->default(0);
            $table->decimal('opening_foreign_debit', 20, 4)->default(0);
            $table->decimal('opening_foreign_credit', 20, 4)->default(0);
            $table->decimal('period_debit_foreign', 20, 4)->default(0);
            $table->decimal('period_credit_foreign', 20, 4)->default(0);
            $table->decimal('closing_foreign_debit', 20, 4)->default(0);
            $table->decimal('closing_foreign_credit', 20, 4)->default(0);
            $table->decimal('signed_closing_foreign', 20, 4)->default(0);
            $table->decimal('signed_functional_equivalent', 20, 4)->default(0);
            $table->decimal('historical_avg_rate', 18, 8)->default(1);
            $table->decimal('revaluation_rate', 18, 8)->nullable();
            $table->decimal('unrealised_fx_diff', 20, 4)->default(0);
            $table->timestamps();

            $table->unique(['organisation_id', 'account_id', 'currency_code', 'accounting_period_id', 'branch_id'], 'uq_fcb_scope');
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('organisation_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('delegation_id')->nullable();
            $table->string('event_type', 100);
            $table->string('auditable_type', 100);
            $table->unsignedBigInteger('auditable_id');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45);
            $table->char('previous_hash', 64);
            $table->char('record_hash', 64);
            $table->timestamp('created_at');
        });

        Schema::create('security_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('organisation_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event_type', 100);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->json('details');
            $table->string('ip_address', 45);
            $table->timestamp('created_at');
        });

        Schema::create('audit_outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('organisation_id');
            $table->enum('source_table', ['audit_logs', 'security_events']);
            $table->unsignedBigInteger('source_record_id');
            $table->json('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->enum('status', ['pending', 'delivered', 'dead_letter'])->default('pending');
            $table->string('worm_etag', 128)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['status', 'attempts', 'created_at']);
        });

        // V3.2 Unconditional Posted-Journal Immutability Triggers (SQLite + MySQL 8, prefix-aware)
        $driver = DB::connection()->getDriverName();
        $p = DB::getTablePrefix();
        if ($driver === 'sqlite') {
            DB::unprepared("
                CREATE TRIGGER trg_je_no_update_posted BEFORE UPDATE ON {$p}journal_entries
                WHEN OLD.status = 'posted'
                BEGIN
                    SELECT RAISE(ABORT, 'POSTED_JOURNAL_HEADER_IMMUTABLE');
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_je_no_delete_posted BEFORE DELETE ON {$p}journal_entries
                WHEN OLD.status = 'posted'
                BEGIN
                    SELECT RAISE(ABORT, 'POSTED_JOURNAL_HEADER_DELETE_FORBIDDEN');
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_insert_posted BEFORE INSERT ON {$p}journal_entry_lines
                WHEN (SELECT status FROM {$p}journal_entries WHERE id = NEW.journal_entry_id) = 'posted'
                BEGIN
                    SELECT RAISE(ABORT, 'CANNOT_INSERT_LINE_INTO_POSTED_JOURNAL');
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_update_posted BEFORE UPDATE ON {$p}journal_entry_lines
                WHEN (SELECT status FROM {$p}journal_entries WHERE id = OLD.journal_entry_id) = 'posted'
                BEGIN
                    SELECT RAISE(ABORT, 'POSTED_JOURNAL_LINE_IMMUTABLE');
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_delete_posted BEFORE DELETE ON {$p}journal_entry_lines
                WHEN (SELECT status FROM {$p}journal_entries WHERE id = OLD.journal_entry_id) = 'posted'
                BEGIN
                    SELECT RAISE(ABORT, 'POSTED_JOURNAL_LINE_DELETE_FORBIDDEN');
                END;
            ");
        } elseif ($driver === 'mysql') {
            DB::unprepared("
                CREATE TRIGGER trg_je_no_update_posted BEFORE UPDATE ON {$p}journal_entries FOR EACH ROW
                BEGIN
                    IF OLD.status = 'posted' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'POSTED_JOURNAL_HEADER_IMMUTABLE';
                    END IF;
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_je_no_delete_posted BEFORE DELETE ON {$p}journal_entries FOR EACH ROW
                BEGIN
                    IF OLD.status = 'posted' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'POSTED_JOURNAL_HEADER_DELETE_FORBIDDEN';
                    END IF;
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_insert_posted BEFORE INSERT ON {$p}journal_entry_lines FOR EACH ROW
                BEGIN
                    IF (SELECT status FROM {$p}journal_entries WHERE id = NEW.journal_entry_id) = 'posted' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CANNOT_INSERT_LINE_INTO_POSTED_JOURNAL';
                    END IF;
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_update_posted BEFORE UPDATE ON {$p}journal_entry_lines FOR EACH ROW
                BEGIN
                    IF (SELECT status FROM {$p}journal_entries WHERE id = OLD.journal_entry_id) = 'posted' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'POSTED_JOURNAL_LINE_IMMUTABLE';
                    END IF;
                END;
            ");
            DB::unprepared("
                CREATE TRIGGER trg_jel_no_delete_posted BEFORE DELETE ON {$p}journal_entry_lines FOR EACH ROW
                BEGIN
                    IF (SELECT status FROM {$p}journal_entries WHERE id = OLD.journal_entry_id) = 'posted' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'POSTED_JOURNAL_LINE_DELETE_FORBIDDEN';
                    END IF;
                END;
            ");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_outbox');
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('foreign_currency_balances');
        Schema::dropIfExists('account_balances');
        Schema::dropIfExists('journal_adjustments');
        Schema::dropIfExists('journal_source_links');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('journals');
        Schema::dropIfExists('period_reopen_logs');
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('financial_years');
    }
};
