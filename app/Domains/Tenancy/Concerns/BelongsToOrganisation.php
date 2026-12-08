<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Concerns;

use App\Domains\Tenancy\Context\TenantContextManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToOrganisation
{
    public static function bootBelongsToOrganisation(): void
    {
        static::addGlobalScope('organisation_scope', function (Builder $builder): void {
            $ctx = app(TenantContextManager::class)->get();
            if ($ctx !== null && $ctx->organisationId !== null) {
                $table = $builder->getModel()->getTable();
                $builder->where("{$table}.organisation_id", $ctx->organisationId);
            }
        });

        static::creating(function (Model $model): void {
            $ctx = app(TenantContextManager::class)->get();
            if ($ctx !== null) {
                if (empty($model->getAttribute('tenant_id'))) {
                    $model->setAttribute('tenant_id', $ctx->tenantId);
                }
                if ($ctx->organisationId !== null && empty($model->getAttribute('organisation_id'))) {
                    $model->setAttribute('organisation_id', $ctx->organisationId);
                }
            }
        });
    }
}
