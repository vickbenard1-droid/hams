<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class Tenant extends Model
{
    protected $fillable = [
        'uuid',
        'slug',
        'name',
        'mode',
        'status',
        'db_tier',
        'db_connection_key',
    ];

    protected static function booted(): void
    {
        self::creating(function (Tenant $tenant): void {
            if (empty($tenant->uuid)) {
                $tenant->uuid = (string) Str::uuid();
            }
        });
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
