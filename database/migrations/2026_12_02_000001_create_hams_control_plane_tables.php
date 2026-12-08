<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('slug', 100)->unique();
            $table->string('name', 200);
            $table->enum('mode', ['standalone', 'saas'])->default('saas');
            $table->enum('status', ['active', 'suspended', 'cancelled'])->default('active');
            $table->enum('db_tier', ['shared', 'dedicated'])->default('shared');
            $table->string('db_connection_key', 64)->default('shared');
            $table->timestamps();

            $table->index(['status', 'db_tier']);
        });

        Schema::create('tenant_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('domain', 255)->unique();
            $table->boolean('is_primary')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_primary']);
        });

        Schema::create('tenant_databases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained('tenants')->restrictOnDelete()->cascadeOnUpdate();
            $table->string('connection_key', 64)->unique();
            $table->string('kms_key_id', 128);
            $table->text('host_encrypted');
            $table->unsignedSmallInteger('port')->default(3306);
            $table->string('database_name', 128);
            $table->text('username_encrypted');
            $table->text('password_encrypted');
            $table->unsignedInteger('credential_version')->default(1);
            $table->timestamp('rotated_at')->nullable();
            $table->enum('status', ['provisioning', 'active', 'migrating', 'archived'])->default('provisioning');
            $table->timestamps();
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 120)->unique();
            $table->text('setting_value')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->timestamps();
        });

        Schema::create('currencies', function (Blueprint $table): void {
            $table->char('code', 3)->primary();
            $table->string('name', 100);
            $table->string('symbol', 10);
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('uuid')->nullable()->unique()->after('id');
            $table->unsignedBigInteger('primary_tenant_id')->nullable()->after('uuid');
            $table->boolean('is_super_admin')->default(false)->after('password');
            $table->boolean('mfa_enabled')->default(false)->after('is_super_admin');
            $table->text('mfa_secret_encrypted')->nullable()->after('mfa_enabled');
            $table->unsignedTinyInteger('failed_login_attempts')->default(0)->after('mfa_secret_encrypted');
            $table->timestamp('locked_until')->nullable()->after('failed_login_attempts');
            $table->boolean('is_active')->default(true)->after('locked_until');
            $table->timestamp('last_login_at')->nullable()->after('is_active');

            $table->index(['primary_tenant_id', 'is_active']);
        });

        Schema::create('pwa_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('device_uuid')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete()->cascadeOnUpdate();
            $table->string('device_name', 150);
            $table->enum('auth_mode', ['webauthn_prf', 'passphrase_argon2id']);
            $table->boolean('is_shared_device')->default(false);
            $table->string('kdf_algorithm_version', 30)->default('argon2id-v1');
            $table->unsignedSmallInteger('key_version')->default(1);
            $table->char('kdf_salt', 64);
            $table->string('webauthn_credential_id', 255)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pwa_devices');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['primary_tenant_id', 'is_active']);
            $table->dropColumn([
                'uuid', 'primary_tenant_id', 'is_super_admin', 'mfa_enabled',
                'mfa_secret_encrypted', 'failed_login_attempts', 'locked_until',
                'is_active', 'last_login_at',
            ]);
        });
        Schema::dropIfExists('currencies');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('tenant_databases');
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('tenants');
    }
};
