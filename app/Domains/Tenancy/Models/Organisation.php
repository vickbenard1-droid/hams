<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class Organisation extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'legal_name', 'trading_name', 'tin', 'rc_number',
        'functional_currency', 'country_code', 'fiscal_year_start_month',
        'accounting_basis', 'inventory_valuation_method', 'is_active',
    ];

    protected static function booted(): void
    {
        self::creating(function (Organisation $org): void {
            if (empty($org->uuid)) {
                $org->uuid = (string) Str::uuid();
            }
        });
    }
}
