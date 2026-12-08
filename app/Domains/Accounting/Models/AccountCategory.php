<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

final class AccountCategory extends Model
{
    use BelongsToOrganisation;

    protected $fillable = ['tenant_id', 'organisation_id', 'code', 'name', 'account_type'];
}
