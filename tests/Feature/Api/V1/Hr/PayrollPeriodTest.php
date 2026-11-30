<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Employees\Infrastructure\Models\EmployeeCompensation;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollPeriodTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function actingAsHr(): User
    {
        $hr = $this->makeHrUser();
        Sanctum::actingAs($hr);

        return $hr;
    }

    /**
     * @return array<string, string>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'period' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
        ], $overrides);
    }

    public function test_hr_creates_draft_payroll_period_with_default_pay_date(): void
    {
        $this->actingAsHr();

        $this->postJson('/api/v1/hr/payroll-periods', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period.period', '2026-10')
            ->assertJsonPath('data.period.status', 'draft')
            ->assertJsonPath('data.period.pay_date', '2026-10-25');

        $this->assertDatabaseHas('payroll_periods', [
            'period' => '2026-10',
            'status' => 'draft',
        ]);
    }

    public function test_period_must_be_unique_and_valid_yyyy_mm(): void
    {
        $this->actingAsHr();

        $this->postJson('/api/v1/hr/payroll-periods', $this->payload())->assertStatus(201);

        $this->postJson('/api/v1/hr/payroll-periods', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('period');

        $this->postJson('/api/v1/hr/payroll-periods', $this->payload(['period' => '2026-13']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('period');
    }

    public function test_employee_cannot_manage_payroll_periods(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());

        $this->postJson('/api/v1/hr/payroll-periods', $this->payload())->assertForbidden();
        $this->getJson('/api/v1/hr/payroll-periods')->assertForbidden();
    }

    public function test_hr_lists_periods_with_statement_counts(): void
    {
        $this->actingAsHr();

        PayrollPeriod::create([
            'period' => '2026-09',
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-09-30',
            'pay_date' => '2026-09-25',
            'status' => 'draft',
        ]);

        $newer = PayrollPeriod::create([
            'period' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'pay_date' => '2026-10-25',
            'status' => 'draft',
        ]);

        $employee = $this->makeEmployeeRecord();
        $compensation = EmployeeCompensation::create([
            'employee_id' => $employee->id,
            'currency' => 'IDR',
            'base_salary' => 5000000,
            'transport_allowance' => 400000,
            'meal_allowance' => 550000,
            'effective_from' => '2026-01-01',
        ]);

        SalaryStatement::create([
            'payroll_period_id' => $newer->id,
            'employee_id' => $employee->id,
            'employee_compensation_id' => $compensation->id,
            'version' => 1,
            'currency' => 'IDR',
            'total_earnings' => 0,
            'total_deductions' => 0,
            'net_salary' => 0,
            'status' => 'draft',
            'flags' => [],
        ]);

        $this->getJson('/api/v1/hr/payroll-periods')
            ->assertOk()
            ->assertJsonPath('data.periods.0.period', '2026-10')
            ->assertJsonPath('data.periods.0.statement_count', 1)
            ->assertJsonPath('data.periods.1.period', '2026-09')
            ->assertJsonPath('data.periods.1.statement_count', 0);
    }
}
