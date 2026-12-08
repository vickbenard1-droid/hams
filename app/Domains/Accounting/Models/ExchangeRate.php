<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

final class ExchangeRate extends Model
{
    use BelongsToOrganisation;

    protected $fillable = [
        'tenant_id', 'organisation_id', 'from_currency', 'to_currency',
        'rate', 'rate_type', 'rate_date', 'source',
    ];

    protected function casts(): array
    {
        return ['rate_date' => 'date'];
    }
}
