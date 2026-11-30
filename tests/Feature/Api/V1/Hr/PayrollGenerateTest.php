<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollGenerateTest extends TestCase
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
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'pay_date' => '2026-10-25',
            'status' => 'draft',
        ], $overrides));
    }

    private function approvedOvertime(int $employeeId, float $hours = 6.0, string $date = '2026-10-20'): AdministrativeRequest
    {
        return AdministrativeRequest::create([
            'employee_id' => $employeeId,
            'request_type' => AdministrativeRequest::TYPE_LEMBUR,
            'start_date' => $date,
            'end_date' => $date,
            'overtime_date' => $date,
            'overtime_hours' => $hours,
            'reason' => 'Menyelesaikan laporan bulanan.',
            'status' => AdministrativeRequest::STATUS_APPROVED,
            'submitted_at' => now(),
            'decided_at' => now(),
        ]);
    }

    public function test_generate_creates_draft_statement_from_compensation_and_approved_overtime(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord();
        $this->makeCompensation($employee);
        $overtime = $this->approvedOvertime($employee->id, 6);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertOk()
            ->assertJsonPath('data.generated', 1)
            ->assertJsonPath('data.skipped_without_compensation', 0);

        $this->assertDatabaseHas('salary_statements', [
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'status' => 'draft',
            'total_earnings' => 6190000,
            'total_deductions' => 0,
            'net_salary' => 6190000,
        ]);

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertSame(4, $statement->components()->count());
        $this->assertDatabaseHas('salary_components', [
            'salary_statement_id' => $statement->id,
            'code' => 'overtime',
            'source' => 'request',
            'source_ref' => (string) $overtime->id,
            'quantity' => 6,
            'rate' => 40000,
            'amount' => 240000,
        ]);
    }

    public function test_generate_skips_employees_without_active_compensation(): void
    {
        $this->actingAsHr();

        $this->makeEmployeeRecord();
        $terminated = $this->makeEmployeeRecord(['employment_status' => 'terminated']);
        $this->makeCompensation($terminated);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertOk()
            ->assertJsonPath('data.generated', 0)
            ->assertJsonPath('data.skipped_without_compensation', 1);

        $this->assertDatabaseCount('salary_statements', 0);
    }

    public function test_generate_flags_overtime_above_twenty_hours(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord();
        $this->makeCompensation($employee);
        $this->approvedOvertime($employee->id, 21);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $statement = SalaryStatement::query()->where('employee_id', $employee->id)->firstOrFail();

        $this->assertContains('overtime_over_20h', $statement->flags);
        $this->assertSame(6790000.0, (float) $statement->net_salary);
    }

    public function test_generate_replaces_previous_drafts(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord();
        $this->makeCompensation($employee);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();
        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertOk()
            ->assertJsonPath('data.generated', 1);

        $this->assertDatabaseCount('salary_statements', 1);
        $statement = SalaryStatement::query()->firstOrFail();
        $this->assertSame(3, $statement->components()->count());
    }

    public function test_generate_is_rejected_after_period_is_approved(): void
    {
        $this->actingAsHr();

        $period = $this->makePeriod(['status' => 'approved']);

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');
    }

    public function test_hr_lists_period_statements_with_employee_names(): void
    {
        $this->actingAsHr();

        $employee = $this->makeEmployeeRecord(['full_name' => 'Rina Pratiwi']);
        $this->makeCompensation($employee);
        $period = $this->makePeriod();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/generate")->assertOk();

        $this->getJson("/api/v1/hr/payroll-periods/{$period->id}/statements")
            ->assertOk()
            ->assertJsonCount(1, 'data.statements')
            ->assertJsonPath('data.statements.0.employee.name', 'Rina Pratiwi')
            ->assertJsonPath('data.statements.0.status', 'draft')
            ->assertJsonPath('data.statements.0.net_salary', '5950000.00');
    }
}
