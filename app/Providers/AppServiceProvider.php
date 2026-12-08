<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Tenancy\Context\TenantContextManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContextManager::class, fn (): TenantContextManager => new TenantContextManager());
    }

    public function boot(): void
    {
        //
    }
}
