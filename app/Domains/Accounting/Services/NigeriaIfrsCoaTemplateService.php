<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Services;

use App\Domains\Accounting\Models\AccountCategory;
use App\Domains\Accounting\Models\ChartOfAccount;
use Illuminate\Support\Facades\DB;

/**
 * Seeds a Nigeria-first, IFRS-aligned standard Chart of Accounts for an organisation.
 */
final class NigeriaIfrsCoaTemplateService
{
    public function seedForCurrentOrganisation(): int
    {
        return DB::transaction(function (): int {
            $categories = [
                'AST' => ['name' => 'Assets', 'type' => 'asset'],
                'LIA' => ['name' => 'Liabilities', 'type' => 'liability'],
                'EQT' => ['name' => 'Equity', 'type' => 'equity'],
                'REV' => ['name' => 'Revenue', 'type' => 'revenue'],
                'EXP' => ['name' => 'Expenses', 'type' => 'expense'],
            ];

            $catIds = [];
            foreach ($categories as $code => $meta) {
                $cat = AccountCategory::query()->firstOrCreate(
                    ['code' => $code],
                    ['name' => $meta['name'], 'account_type' => $meta['type']]
                );
                $catIds[$code] = $cat->id;
            }

            $accounts = [
                // Assets
                ['1000', 'Cash & Bank — Operating (NGN)', 'AST', 'asset', 'debit', 'current_asset', 'cash_equivalent', false, true],
                ['1010', 'Cash & Bank — USD Account', 'AST', 'asset', 'debit', 'current_asset', 'cash_equivalent', false, true],
                ['1100', 'Accounts Receivable Control', 'AST', 'asset', 'debit', 'current_asset', 'operating', true, false],
                ['1200', 'Inventory Asset Control', 'AST', 'asset', 'debit', 'current_asset', 'operating', true, false],
                ['1300', 'Input VAT Receivable', 'AST', 'asset', 'debit', 'current_asset', 'operating', false, true],
                ['1500', 'Property, Plant & Equipment', 'AST', 'asset', 'debit', 'non_current_asset', 'investing', false, true],
                ['1590', 'Accumulated Depreciation — PPE', 'AST', 'asset', 'credit', 'non_current_asset', 'operating', false, true],
                // Liabilities
                ['2000', 'Accounts Payable Control', 'LIA', 'liability', 'credit', 'current_liability', 'operating', true, false],
                ['2050', 'GRNI Clearing Account', 'LIA', 'liability', 'credit', 'current_liability', 'operating', true, false],
                ['2100', 'Output VAT Payable', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                ['2110', 'Withholding Tax (WHT) Payable', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                ['2120', 'PAYE Tax Payable', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                ['2130', 'Pension Payable (CPS)', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                ['2140', 'Corporate Income Tax Payable', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                ['2200', 'Salaries & Wages Payable', 'LIA', 'liability', 'credit', 'current_liability', 'operating', false, true],
                // Equity
                ['3000', 'Share Capital', 'EQT', 'equity', 'credit', 'equity', 'financing', false, true],
                ['3100', 'Retained Earnings', 'EQT', 'equity', 'credit', 'equity', 'none', false, false],
                // Revenue
                ['4000', 'Sales Revenue', 'REV', 'revenue', 'credit', 'operating_revenue', 'operating', false, true],
                ['4900', 'Realised Foreign Exchange Gain', 'REV', 'revenue', 'credit', 'other_income', 'operating', false, true],
                ['4910', 'Unrealised Foreign Exchange Gain', 'REV', 'revenue', 'credit', 'other_income', 'operating', false, true],
                // Expenses
                ['5000', 'Cost of Goods Sold (COGS)', 'EXP', 'expense', 'debit', 'cost_of_sales', 'operating', false, true],
                ['6000', 'Salaries & Wages Expense', 'EXP', 'expense', 'debit', 'operating_expense', 'operating', false, true],
                ['6010', 'Employer Pension Expense', 'EXP', 'expense', 'debit', 'operating_expense', 'operating', false, true],
                ['6100', 'Utilities & Office Expense', 'EXP', 'expense', 'debit', 'operating_expense', 'operating', false, true],
                ['6200', 'Bank Charges Expense', 'EXP', 'expense', 'debit', 'operating_expense', 'operating', false, true],
                ['6300', 'Depreciation Expense', 'EXP', 'expense', 'debit', 'operating_expense', 'operating', false, true],
                ['6900', 'Realised Foreign Exchange Loss', 'EXP', 'expense', 'debit', 'other_expense', 'operating', false, true],
                ['6910', 'Unrealised Foreign Exchange Loss', 'EXP', 'expense', 'debit', 'other_expense', 'operating', false, true],
                ['6990', 'FX Rounding Adjustment', 'EXP', 'expense', 'debit', 'other_expense', 'operating', false, true],
            ];

            $count = 0;
            foreach ($accounts as [$code, $name, $catCode, $type, $normal, $ifrs, $cf, $isCtrl, $manual]) {
                ChartOfAccount::query()->firstOrCreate(
                    ['code' => $code],
                    [
                        'category_id' => $catIds[$catCode],
                        'name' => $name,
                        'account_type' => $type,
                        'normal_balance' => $normal,
                        'ifrs_classification' => $ifrs,
                        'cash_flow_category' => $cf,
                        'is_control_account' => $isCtrl,
                        'allow_manual_posting' => $manual,
                        'is_active' => true,
                    ]
                );
                $count++;
            }

            return $count;
        });
    }
}
