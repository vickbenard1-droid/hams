<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

final class Branch extends Model
{
    use BelongsToOrganisation;

    protected $fillable = ['tenant_id', 'organisation_id', 'code', 'name', 'is_head_office', 'is_active'];
}
