<?php

namespace Tests\Feature\Api\V1\App;

use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class SalaryStatementTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function period(string $period = '2026-10'): PayrollPeriod
    {
        $start = \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $period.'-01');

        return PayrollPeriod::create([
            'period' => $period,
            'starts_on' => $start->toDateString(),
            'ends_on' => $start->endOfMonth()->toDateString(),
            'pay_date' => $start->startOfMonth()->addDays(24)->toDateString(),
            'status' => PayrollPeriod::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $components
     */
    private function statement(Employee $employee, PayrollPeriod $period, array $overrides = [], array $components = []): SalaryStatement
    {
        $compensation = $this->makeCompensation($employee);

        $statement = SalaryStatement::create(array_merge([
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'employee_compensation_id' => $compensation->id,
            'version' => 1,
            'currency' => 'IDR',
            'total_earnings' => 5950000,
            'total_deductions' => 0,
            'net_salary' => 5950000,
            'status' => SalaryStatement::STATUS_PUBLISHED,
            'flags' => [],
            'published_at' => now(),
        ], $overrides));

        foreach ($components as $component) {
            $statement->components()->create($component);
        }

        return $statement;
    }

    private function employeeUser(array $attributes = []): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord(array_merge(['user_id' => $user->id], $attributes));
        Sanctum::actingAs($user);

        return [$user, $employee];
    }

    public function test_employee_lists_only_own_published_statements(): void
    {
        [, $employee] = $this->employeeUser(['full_name' => 'Rina Pratiwi']);
        $colleague = $this->makeEmployeeRecord(['full_name' => 'Budi Santoso']);
        $october = $this->period('2026-10');

        $this->statement($employee, $october);
        $this->statement($employee, $this->period('2026-09'), ['status' => SalaryStatement::STATUS_DRAFT]);
        $this->statement($colleague, $october);

        $this->getJson('/api/v1/salary-statements')
            ->assertOk()
            ->assertJsonCount(1, 'data.statements')
            ->assertJsonPath('data.statements.0.period', '2026-10')
            ->assertJsonPath('data.statements.0.net_salary', '5950000.00')
            ->assertJsonPath('data.statements.0.employee.name', 'Rina Pratiwi');
    }

    public function test_employee_cannot_read_another_employees_statement(): void
    {
        [, $employee] = $this->employeeUser();
        $other = $this->makeEmployeeRecord();
        $statement = $this->statement($other, $this->period());

        $this->getJson("/api/v1/salary-statements/{$statement->id}")->assertNotFound();
        $this->assertNotNull($employee);
    }

    public function test_employee_cannot_read_draft_statement(): void
    {
        [, $employee] = $this->employeeUser();
        $statement = $this->statement($employee, $this->period(), ['status' => SalaryStatement::STATUS_DRAFT]);

        $this->getJson("/api/v1/salary-statements/{$statement->id}")->assertNotFound();
    }

    public function test_employee_without_employee_record_gets_empty_list(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());

        $this->getJson('/api/v1/salary-statements')
            ->assertOk()
            ->assertJsonCount(0, 'data.statements');
    }

    public function test_statement_detail_includes_components_and_net_salary(): void
    {
        [, $employee] = $this->employeeUser(['full_name' => 'Rina Pratiwi']);

        $statement = $this->statement($employee, $this->period(), [
            'total_earnings' => 5000000,
            'total_deductions' => 50000,
            'net_salary' => 4950000,
        ], [
            [
                'kind' => 'earning',
                'code' => 'base_salary',
                'label' => 'Gaji Pokok',
                'amount' => 5000000,
                'source' => 'compensation',
                'sort_order' => 0,
            ],
            [
                'kind' => 'deduction',
                'code' => 'manual_adjustment',
                'label' => 'Keterlambatan',
                'explanation' => '2 × Rp 25.000',
                'amount' => 50000,
                'source' => 'manual',
                'sort_order' => 1,
            ],
        ]);

        $this->getJson("/api/v1/salary-statements/{$statement->id}")
            ->assertOk()
            ->assertJsonPath('data.statement.employee.name', 'Rina Pratiwi')
            ->assertJsonPath('data.statement.status', 'published')
            ->assertJsonPath('data.statement.earnings.0.code', 'base_salary')
            ->assertJsonPath('data.statement.earnings.0.amount', '5000000.00')
            ->assertJsonPath('data.statement.deductions.0.code', 'manual_adjustment')
            ->assertJsonPath('data.statement.total_earnings', '5000000.00')
            ->assertJsonPath('data.statement.total_deductions', '50000.00')
            ->assertJsonPath('data.statement.net_salary', '4950000.00');
    }
}
