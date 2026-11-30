<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollReviewApproveTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function actingAsHr(): User
    {
        $hr = $this->makeHrUser();
        Sanctum::actingAs($hr);

        return $hr;
    }

    private function period(array $overrides = []): PayrollPeriod
    {
        return PayrollPeriod::create(array_merge([
            'period' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'pay_date' => '2026-10-25',
            'status' => PayrollPeriod::STATUS_DRAFT,
        ], $overrides));
    }

    private function statement(PayrollPeriod $period, array $overrides = []): SalaryStatement
    {
        $employee = $this->makeEmployeeRecord();
        $compensation = $this->makeCompensation($employee);

        return SalaryStatement::create(array_merge([
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'employee_compensation_id' => $compensation->id,
            'version' => 1,
            'currency' => 'IDR',
            'total_earnings' => 5950000,
            'total_deductions' => 0,
            'net_salary' => 5950000,
            'status' => SalaryStatement::STATUS_DRAFT,
            'flags' => [],
        ], $overrides));
    }

    public function test_hr_reviews_a_draft_statement(): void
    {
        $hr = $this->actingAsHr();
        $statement = $this->statement($this->period());

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/review")
            ->assertOk()
            ->assertJsonPath('data.statement.status', 'reviewed')
            ->assertJsonPath('data.statement.id', $statement->id);

        $this->assertDatabaseHas('salary_statements', [
            'id' => $statement->id,
            'status' => 'reviewed',
            'reviewed_by' => $hr->id,
        ]);
        $this->assertNotNull($statement->fresh()->reviewed_at);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'salary_statement',
            'entity_id' => (string) $statement->id,
            'action' => 'salary.reviewed',
        ]);
    }

    public function test_reviewing_an_already_reviewed_statement_conflicts(): void
    {
        $this->actingAsHr();
        $statement = $this->statement($this->period(), ['status' => SalaryStatement::STATUS_REVIEWED]);

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/review")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'STATE_NOT_TRANSITIONABLE');
    }

    public function test_approve_requires_every_statement_reviewed(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $this->statement($period, ['status' => SalaryStatement::STATUS_REVIEWED]);
        $this->statement($period);

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');

        $this->assertSame(PayrollPeriod::STATUS_DRAFT, $period->fresh()->status);
    }

    public function test_approve_marks_period_approved_when_all_statements_reviewed(): void
    {
        $hr = $this->actingAsHr();
        $period = $this->period();
        $this->statement($period, ['status' => SalaryStatement::STATUS_REVIEWED]);
        $this->statement($period, ['status' => SalaryStatement::STATUS_REVIEWED]);

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.period.status', 'approved')
            ->assertJsonPath('data.period.statement_count', 2);

        $this->assertDatabaseHas('payroll_periods', [
            'id' => $period->id,
            'status' => 'approved',
            'approved_by' => $hr->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'payroll_period',
            'entity_id' => (string) $period->id,
            'action' => 'payroll_period.approved',
        ]);
    }

    public function test_approve_rejects_empty_period(): void
    {
        $this->actingAsHr();
        $period = $this->period();

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');
    }

    public function test_employee_cannot_review_or_approve(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());
        $period = $this->period();
        $statement = $this->statement($period);

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/review")->assertForbidden();
        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/approve")->assertForbidden();
    }
}
