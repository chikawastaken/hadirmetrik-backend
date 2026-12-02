<?php

namespace App\Modules\Payroll\Application\GenerateStatements;

use App\Modules\Attendance\Contracts\AbsenceDirectory;
use App\Modules\Attendance\Contracts\LateArrivalDirectory;
use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Employees\Contracts\EmployeeCompensationDirectory;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Leave\Contracts\ApprovedOvertimeDirectory;
use App\Modules\Leave\Contracts\Data\ApprovedOvertime;
use App\Modules\Payroll\Application\Exceptions\PeriodStateConflict;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;

final class GenerateStatements
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly EmployeeDirectory $employees,
        private readonly EmployeeCompensationDirectory $compensations,
        private readonly ApprovedOvertimeDirectory $overtimes,
        private readonly LateArrivalDirectory $lateArrivals,
        private readonly AbsenceDirectory $absences,
    ) {}

    /**
     * @return array{generated:int, skipped_without_compensation:int}
     */
    public function execute(PayrollPeriod $period, int $actorUserId): array
    {
        return DB::transaction(function () use ($period, $actorUserId): array {
            if ($period->status !== PayrollPeriod::STATUS_DRAFT) {
                throw new PeriodStateConflict('Hanya periode draft yang dapat di-generate.', 'PERIOD_NOT_READY');
            }

            if ($period->statements()->where('status', '!=', SalaryStatement::STATUS_DRAFT)->exists()) {
                throw new PeriodStateConflict(
                    'Periode ini sudah memiliki slip yang ditinjau atau dipublikasikan.',
                    'PERIOD_NOT_READY',
                );
            }

            $period->statements()->where('status', SalaryStatement::STATUS_DRAFT)->delete();

            $generated = 0;
            $skipped = 0;
            $rate = (float) config('hadirmetrik.payroll.overtime_hourly_rate', 40000);
            $flagHours = (float) config('hadirmetrik.payroll.overtime_flag_hours', 20);

            foreach ($this->employees->activeEmployees() as $employee) {
                $compensation = $this->compensations->activeFor(
                    $employee->id,
                    $period->ends_on->toDateString(),
                );

                if ($compensation === null) {
                    $skipped++;

                    continue;
                }

                $statement = SalaryStatement::create([
                    'payroll_period_id' => $period->id,
                    'employee_id' => $employee->id,
                    'employee_compensation_id' => $compensation->id,
                    'version' => 1,
                    'currency' => $compensation->currency,
                    'status' => SalaryStatement::STATUS_DRAFT,
                    'flags' => [],
                ]);

                $sort = 0;
                $earnings = [
                    ['base_salary', 'Gaji Pokok', $compensation->baseSalary],
                    ['transport', 'Tunjangan Transport', $compensation->transportAllowance],
                    ['meal', 'Tunjangan Makan', $compensation->mealAllowance],
                ];

                foreach ($earnings as [$code, $label, $amount]) {
                    if ($amount <= 0) {
                        continue;
                    }

                    SalaryComponent::create([
                        'salary_statement_id' => $statement->id,
                        'kind' => SalaryComponent::KIND_EARNING,
                        'code' => $code,
                        'label' => $label,
                        'amount' => round($amount, 2),
                        'source' => SalaryComponent::SOURCE_COMPENSATION,
                        'sort_order' => $sort++,
                    ]);
                }

                $totalOvertimeHours = 0.0;
                $overtimes = $this->overtimes->approvedOvertimeFor(
                    $employee->id,
                    $period->starts_on->toDateString(),
                    $period->ends_on->toDateString(),
                );

                foreach ($overtimes as $overtime) {
                    $totalOvertimeHours += $overtime->hours;

                    SalaryComponent::create([
                        'salary_statement_id' => $statement->id,
                        'kind' => SalaryComponent::KIND_EARNING,
                        'code' => 'overtime',
                        'label' => 'Lembur',
                        'explanation' => $this->overtimeExplanation($overtime, $rate),
                        'quantity' => $overtime->hours,
                        'rate' => $rate,
                        'amount' => round($overtime->hours * $rate, 2),
                        'source' => SalaryComponent::SOURCE_REQUEST,
                        'source_ref' => (string) $overtime->requestId,
                        'sort_order' => $sort++,
                    ]);
                }

                $statement->recalculateTotals();

                $lateDates = $this->lateArrivals->lateDatesFor(
                    $employee->id,
                    $period->starts_on->toDateString(),
                    $period->ends_on->toDateString(),
                );

                if ($lateDates !== []) {
                    $lateRate = (float) config('hadirmetrik.payroll.late_penalty_amount', 25000);
                    $lateCount = count($lateDates);

                    SalaryComponent::create([
                        'salary_statement_id' => $statement->id,
                        'kind' => SalaryComponent::KIND_DEDUCTION,
                        'code' => 'late_penalty',
                        'label' => 'Potongan Keterlambatan',
                        'explanation' => sprintf('%d hari × Rp %s', $lateCount, number_format($lateRate, 0, '.', '')),
                        'quantity' => $lateCount,
                        'rate' => $lateRate,
                        'amount' => round($lateCount * $lateRate, 2),
                        'source' => SalaryComponent::SOURCE_ATTENDANCE,
                        'sort_order' => $sort++,
                    ]);

                    $statement->recalculateTotals();
                    $statement->addFlag('late_deduction');
                }

                $absenceDates = $this->absences->absentDatesFor(
                    $employee->id,
                    $period->starts_on->toDateString(),
                    $period->ends_on->toDateString(),
                );

                $workingDays = $this->workingDaysInPeriod($period);

                if ($absenceDates !== [] && $workingDays > 0 && (float) $compensation->baseSalary > 0) {
                    $dailyRate = round((float) $compensation->baseSalary / $workingDays, 2);
                    $absenceCount = count($absenceDates);

                    SalaryComponent::create([
                        'salary_statement_id' => $statement->id,
                        'kind' => SalaryComponent::KIND_DEDUCTION,
                        'code' => 'absence',
                        'label' => 'Potongan Absen',
                        'explanation' => sprintf('%d hari × Rp %s', $absenceCount, number_format($dailyRate, 0, ',', '.')),
                        'quantity' => $absenceCount,
                        'rate' => $dailyRate,
                        'amount' => round($absenceCount * $dailyRate, 2),
                        'source' => SalaryComponent::SOURCE_ATTENDANCE,
                        'sort_order' => $sort++,
                    ]);

                    $statement->recalculateTotals();
                    $statement->addFlag('absence_deduction');
                }

                if ((float) $statement->net_salary < 0) {
                    $statement->addFlag('negative_net_salary');
                }

                if ($totalOvertimeHours > $flagHours) {
                    $statement->addFlag('overtime_over_20h');
                }

                $generated++;
            }

            $this->auditLogger->log(
                'payroll_period',
                (string) $period->id,
                'payroll_period.generated',
                null,
                [
                    'statement_count' => $generated,
                    'skipped_without_compensation' => $skipped,
                ],
                null,
                $actorUserId,
            );

            return [
                'generated' => $generated,
                'skipped_without_compensation' => $skipped,
            ];
        });
    }

    private function overtimeExplanation(ApprovedOvertime $overtime, float $rate): string
    {
        return sprintf(
            '%s jam × Rp %s',
            rtrim(rtrim(number_format($overtime->hours, 2, '.', ''), '0'), '.'),
            number_format($rate, 0, '.', ''),
        );
    }

    private function workingDaysInPeriod(PayrollPeriod $period): int
    {
        $workingDays = (array) config('hadirmetrik.payroll.working_days', [1, 2, 3, 4, 5]);
        $cursor = $period->starts_on->toImmutable();
        $end = $period->ends_on->toImmutable();
        $count = 0;

        while ($cursor->lessThanOrEqualTo($end)) {
            if (in_array($cursor->dayOfWeek, $workingDays, true)) {
                $count++;
            }

            $cursor = $cursor->addDay();
        }

        return $count;
    }
}
