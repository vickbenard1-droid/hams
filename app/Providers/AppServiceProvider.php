<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Tenancy\Context\TenantContextManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContextManager::class, fn (): TenantContextManager => new TenantContextManager());
    }

    public function boot(): void
    {
        try {
            $mode = DB::table('system_settings')
                ->where('setting_key', 'platform.deployment_mode')
                ->value('setting_value');

            if (in_array($mode, ['saas', 'standalone'], true)) {
                config(['hams.deployment_mode' => $mode]);
            }
        } catch (Throwable) {
            // Ignore during initial migrations or before DB is ready
        }
    }
}
