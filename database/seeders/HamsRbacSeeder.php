<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class HamsRbacSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'super_administrator', 'scope' => 'platform'],
            ['name' => 'platform_support', 'scope' => 'platform'],
            ['name' => 'accounting_firm_owner', 'scope' => 'tenant'],
            ['name' => 'firm_administrator', 'scope' => 'tenant'],
            ['name' => 'chartered_accountant', 'scope' => 'organisation'],
            ['name' => 'senior_accountant', 'scope' => 'organisation'],
            ['name' => 'junior_accountant', 'scope' => 'organisation'],
            ['name' => 'bookkeeper', 'scope' => 'organisation'],
            ['name' => 'auditor', 'scope' => 'organisation'],
            ['name' => 'finance_manager', 'scope' => 'organisation'],
            ['name' => 'finance_officer', 'scope' => 'organisation'],
            ['name' => 'cashier', 'scope' => 'branch'],
            ['name' => 'payroll_officer', 'scope' => 'organisation'],
            ['name' => 'tax_officer', 'scope' => 'organisation'],
            ['name' => 'inventory_manager', 'scope' => 'organisation'],
            ['name' => 'business_owner', 'scope' => 'organisation'],
            ['name' => 'department_manager', 'scope' => 'branch'],
            ['name' => 'employee', 'scope' => 'branch'],
            ['name' => 'read_only_user', 'scope' => 'organisation'],
        ];

        foreach ($roles as $role) {
            DB::table('roles')->updateOrInsert(
                ['tenant_id' => 0, 'name' => $role['name'], 'guard_name' => 'sanctum'],
                ['scope' => $role['scope'], 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $permissions = [
            'organisations.manage', 'branches.manage', 'coa.view', 'coa.manage',
            'journals.create', 'journals.approve', 'journals.post', 'journals.reverse',
            'periods.close', 'periods.lock', 'period.reopen.request', 'period.reopen.approve',
            'period.post_adjustment', 'reports.view', 'audit.view',
        ];

        foreach ($permissions as $perm) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $perm, 'guard_name' => 'sanctum'],
                ['created_at' => now(), 'updated_at' => now()]
            );
        }
    }
}
