<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Models;

use App\Domains\Tenancy\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

final class ChartOfAccount extends Model
{
    use BelongsToOrganisation;

    protected $table = 'chart_of_accounts';

    protected $fillable = [
        'tenant_id', 'organisation_id', 'parent_id', 'category_id', 'code', 'name',
        'account_type', 'normal_balance', 'ifrs_classification', 'cash_flow_category',
        'currency_code', 'is_control_account', 'allow_manual_posting', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_control_account' => 'boolean',
            'allow_manual_posting' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
