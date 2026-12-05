<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Employees\Infrastructure\Models\Shift;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollLateDeductionTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function actingAsHr(): User
    {
        $hr = $this->makeHrUser();
        Sanctum::actingAs($hr);

        return $hr;
    }

    private function makePeriod(array $overrides = []): PayrollPeriod
    {
        return PayrollPeriod::create(array_merge([
            'period' => '2026-10',
            'starts_on' => '2026-10-05',
            'ends_on' => '2026-10-09',
            'pay_date' => '2026-10-25',
            'status' => 'draft',
        ], $overrides));
    }

    private function assignShift(Employee $employee, string $start = '08:00:00'): Shift
    {
        $shift = $this->makeShift(['start_time' => $start, 'end_time' => '17:00:00']);

        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-10-01',
            'effective_to' => '2026-10-31',
        ]);

        return $shift;
    }

    private function clockIn(Employee $employee, string $date, string $time): ClockRecord
    {
        $clockIn = CarbonImmutable::parse($date.' '.$time, 'Asia/Jakarta')->utc();

        return ClockRecord::create([
            'user_id' => $employee->user_id,
            'date' => $date,
            'clock_in' => $clockIn,
            'status' => 'synced',
        ]);
    }

    public function test_generate_adds_one_late_penalty_component_for_late_check_ins(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $this->clockIn($employee, '2026-10-05', '08:00:00');
        $this->clockIn($employee, '2026-10-06', '08:00:00');
        $this->clockIn($employee, '2026-10-07', '08:00:00');
        $this->clockIn($employee, '2026-10-08', '08:06:00');
        $this->clockIn($employee, '2026-10-09', '08:20:00');
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertOk()
            ->assertJsonPath('data.generated', 1);

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertDatabaseHas('salary_components', [
            'salary_statement_id' => $statement->id,
            'kind' => SalaryComponent::KIND_DEDUCTION,
            'code' => 'late_penalty',
            'source' => SalaryComponent::SOURCE_ATTENDANCE,
            'quantity' => 2,
            'rate' => 25000,
            'amount' => 50000,
        ]);
        $this->assertSame(50000.0, (float) $statement->total_deductions);
        $this->assertSame(5900000.0, (float) $statement->net_salary);
        $this->assertContains('late_deduction', $statement->flags);
    }

    public function test_check_in_exactly_within_grace_is_not_deducted(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->assignShift($employee);
        $this->clockIn($employee, '2026-10-05', '08:05:00');
        $this->clockIn($employee, '2026-10-06', '08:00:00');
        $this->clockIn($employee, '2026-10-07', '08:00:00');
        $this->clockIn($employee, '2026-10-08', '08:00:00');
        $this->clockIn($employee, '2026-10-09', '08:00:00');
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
        $this->assertNotContains('late_deduction', $statement->flags);
        $this->assertDatabaseMissing('salary_components', [
            'salary_statement_id' => $statement->id,
            'code' => 'late_penalty',
        ]);
    }

    public function test_clock_record_without_shift_assignment_is_ignored(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['user_id' => $this->makeEmployeeUser()->id]);
        $this->makeCompensation($employee);
        $this->clockIn($employee, '2026-10-06', '10:00:00');
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(0.0, (float) $statement->total_deductions);
    }

    public function test_employee_without_user_account_is_not_deducted(): void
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
