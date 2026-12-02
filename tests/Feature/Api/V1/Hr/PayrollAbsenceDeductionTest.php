<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollAbsenceDeductionTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function actingAsHr(): User
    {
        $hr = $this->makeHrUser();
        Sanctum::actingAs($hr);

        return $hr;
    }

    private function makePeriod(string $from = '2026-10-05', string $to = '2026-10-09'): PayrollPeriod
    {
        return PayrollPeriod::create([
            'period' => '2026-10',
            'starts_on' => $from,
            'ends_on' => $to,
            'pay_date' => '2026-10-25',
            'status' => 'draft',
        ]);
    }

    private function assignShift(Employee $employee): void
    {
        $shift = $this->makeShift(['start_time' => '08:00:00', 'end_time' => '17:00:00']);

        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-10-31',
        ]);
    }

    private function clockIn(Employee $employee, string $date): ClockRecord
    {
        $clockIn = CarbonImmutable::parse($date.' 08:00:00', 'Asia/Jakarta')->utc();

        return ClockRecord::create([
            'user_id' => $employee->user_id,
            'date' => $date,
            'clock_in' => $clockIn,
            'status' => 'synced',
        ]);
    }

    private function leave(Employee $employee, string $date, string $status = AdministrativeRequest::STATUS_APPROVED): AdministrativeRequest
    {
        return AdministrativeRequest::create([
            'employee_id' => $employee->id,
            'request_type' => AdministrativeRequest::TYPE_CUTI,
            'start_date' => $date,
            'end_date' => $date,
            'day_count' => 1,
            'reason' => 'Keperluan keluarga.',
            'status' => $status,
            'submitted_at' => now(),
            'decided_at' => now(),
        ]);
    }

    public function test_generate_deducts_absent_working_days_proportionally(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $this->clockIn($employee, '2026-10-05');
        $this->clockIn($employee, '2026-10-06');
        $this->clockIn($employee, '2026-10-07');
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertOk()
            ->assertJsonPath('data.generated', 1);

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertDatabaseHas('salary_components', [
            'salary_statement_id' => $statement->id,
            'kind' => 'deduction',
            'code' => 'absence',
            'source' => 'attendance',
            'quantity' => 2,
            'rate' => 1000000,
            'amount' => 2000000,
        ]);
        $this->assertSame(2000000.0, (float) $statement->total_deductions);
        $this->assertSame(3950000.0, (float) $statement->net_salary);
        $this->assertContains('absence_deduction', $statement->flags);
    }

    public function test_approved_leave_days_are_not_counted_absent(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $this->clockIn($employee, '2026-10-05');
        $this->clockIn($employee, '2026-10-06');
        $this->clockIn($employee, '2026-10-07');
        $this->clockIn($employee, '2026-10-09');
        $this->leave($employee, '2026-10-08');
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
        $this->assertNotContains('absence_deduction', $statement->flags);
    }

    public function test_pending_leave_does_not_excuse_absence(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $this->clockIn($employee, '2026-10-05');
        $this->clockIn($employee, '2026-10-06');
        $this->clockIn($employee, '2026-10-07');
        $this->clockIn($employee, '2026-10-09');
        $this->leave($employee, '2026-10-08', AdministrativeRequest::STATUS_SUBMITTED);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertDatabaseHas('salary_components', [
            'salary_statement_id' => $statement->id,
            'code' => 'absence',
            'quantity' => 1,
            'amount' => 1000000,
        ]);
    }

    public function test_weekend_days_are_not_counted_absent(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        foreach (['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09'] as $date) {
            $this->clockIn($employee, $date);
        }
        $period = $this->makePeriod('2026-10-05', '2026-10-11');

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
    }

    public function test_days_without_shift_assignment_are_not_counted_absent(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
    }

    public function test_employee_without_user_account_is_not_counted_absent(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord();
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
    }
}
