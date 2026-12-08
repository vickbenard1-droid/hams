<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Services;

use App\Domains\Accounting\Services\JournalPostingService;
use App\Domains\Accounting\Services\SequenceGeneratorService;
use App\Domains\Tenancy\Context\ExecutionContext;
use App\Support\Money\DecimalMath;
use Illuminate\Support\Facades\DB;

final class PayrollService
{
    public function __construct(
        private readonly JournalPostingService $postingService,
        private readonly SequenceGeneratorService $sequenceGenerator,
    ) {}

    /**
     * Processes a monthly payroll run using configurable statutory rates (default Nigeria 8%/10% CPS).
     */
    public function processPayrollRun(
        ExecutionContext $ctx,
        int $accountingPeriodId,
        string $payDate,
        string $employeePensionRate,
        string $employerPensionRate,
        string $flatOrComputedPayePerEmployee,
        string $idempotencyKey
    ): object {
        $orgId = (int) $ctx->organisationId;

        return DB::transaction(function () use ($ctx, $orgId, $accountingPeriodId, $payDate, $employeePensionRate, $employerPensionRate, $flatOrComputedPayePerEmployee, $idempotencyKey): object {
            $employees = DB::table('employees')->where('organisation_id', $orgId)->where('is_active', true)->get();

            $totalGross = '0.0000';
            $totalPaye = '0.0000';
            $totalEmpPen = '0.0000';
            $totalEmprPen = '0.0000';
            $totalNet = '0.0000';
            $slips = [];

            foreach ($employees as $emp) {
                $gross = DecimalMath::round4((string) $emp->monthly_gross);
                $bht = DecimalMath::round4((string) $emp->monthly_pensionable_bht);
                $empPen = DecimalMath::mul($bht, $employeePensionRate);
                $emprPen = DecimalMath::mul($bht, $employerPensionRate);
                $paye = DecimalMath::round4($flatOrComputedPayePerEmployee);
                $net = DecimalMath::sub(DecimalMath::sub($gross, $empPen), $paye);

                $totalGross = DecimalMath::add($totalGross, $gross);
                $totalPaye = DecimalMath::add($totalPaye, $paye);
                $totalEmpPen = DecimalMath::add($totalEmpPen, $empPen);
                $totalEmprPen = DecimalMath::add($totalEmprPen, $emprPen);
                $totalNet = DecimalMath::add($totalNet, $net);

                $slips[] = [
                    'employee_id' => $emp->id,
                    'gross_pay' => $gross,
                    'paye_tax' => $paye,
                    'employee_pension' => $empPen,
                    'employer_pension' => $emprPen,
                    'net_pay' => $net,
                ];
            }

            $runNumber = $this->sequenceGenerator->nextNumber(
                $ctx->tenantId,
                $orgId,
                'payroll_run',
                'PAYROLL',
                (int) date('Y', strtotime($payDate))
            );

            $runId = DB::table('payroll_runs')->insertGetId([
                'tenant_id' => $ctx->tenantId,
                'organisation_id' => $orgId,
                'run_number' => $runNumber,
                'accounting_period_id' => $accountingPeriodId,
                'pay_date' => $payDate,
                'total_gross' => $totalGross,
                'total_paye' => $totalPaye,
                'total_employee_pension' => $totalEmpPen,
                'total_employer_pension' => $totalEmprPen,
                'total_net' => $totalNet,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($slips as $slip) {
                DB::table('payslips')->insert(array_merge($slip, [
                    'tenant_id' => $ctx->tenantId,
                    'organisation_id' => $orgId,
                    'payroll_run_id' => $runId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }

            $acc = fn (string $code): int => (int) DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', $code)->value('id');
            $totalPensionPayable = DecimalMath::add($totalEmpPen, $totalEmprPen);
            $journalId = (int) DB::table('journals')->where('organisation_id', $orgId)->value('id');

            $this->postingService->post($ctx, [
                'journal_id' => $journalId,
                'posting_date' => $payDate,
                'description' => "Payroll Run {$runNumber}",
                'reference' => $runNumber,
                'source_type' => 'payroll_runs',
                'source_id' => $runId,
                'posting_component' => 'payroll',
                'idempotency_key' => $idempotencyKey,
                'lines' => [
                    ['account_id' => $acc('6000'), 'transaction_currency' => 'NGN', 'debit_transaction' => $totalGross],
                    ['account_id' => $acc('6010'), 'transaction_currency' => 'NGN', 'debit_transaction' => $totalEmprPen],
                    ['account_id' => $acc('2120'), 'transaction_currency' => 'NGN', 'credit_transaction' => $totalPaye],
                    ['account_id' => $acc('2130'), 'transaction_currency' => 'NGN', 'credit_transaction' => $totalPensionPayable],
                    ['account_id' => $acc('2200'), 'transaction_currency' => 'NGN', 'credit_transaction' => $totalNet],
                ],
            ]);

            return DB::table('payroll_runs')->find($runId);
        });
    }
}
