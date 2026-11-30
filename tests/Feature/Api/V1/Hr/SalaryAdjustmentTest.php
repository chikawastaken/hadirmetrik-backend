<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class SalaryAdjustmentTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function draftStatement(array $overrides = []): SalaryStatement
    {
        $hr = $this->makeHrUser();
        Sanctum::actingAs($hr);

        $period = PayrollPeriod::create([
            'period' => '2026-10',
            'starts_on' => '2026-10-01',
            'ends_on' => '2026-10-31',
            'pay_date' => '2026-10-25',
            'status' => PayrollPeriod::STATUS_DRAFT,
        ]);

        $employee = $this->makeEmployeeRecord();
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
            'status' => SalaryStatement::STATUS_DRAFT,
            'flags' => [],
        ], $overrides));

        foreach ([
            ['base_salary', 'Gaji Pokok', 5000000],
            ['transport', 'Tunjangan Transport', 400000],
            ['meal', 'Tunjangan Makan', 550000],
        ] as $sort => [$code, $label, $amount]) {
            $statement->components()->create([
                'kind' => 'earning',
                'code' => $code,
                'label' => $label,
                'amount' => $amount,
                'source' => 'compensation',
                'sort_order' => $sort,
            ]);
        }

        return $statement;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'deduction',
            'label' => 'Keterlambatan',
            'amount' => 50000,
            'explanation' => '2 × Rp 25.000',
        ], $overrides);
    }

    public function test_hr_adds_earning_and_deduction_adjustments_and_totals_are_recalculated(): void
    {
        $statement = $this->draftStatement();

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/adjustments", $this->payload())
            ->assertOk()
            ->assertJsonPath('data.statement.total_deductions', '50000.00')
            ->assertJsonPath('data.statement.net_salary', '5900000.00');

        $this->assertDatabaseHas('salary_components', [
            'salary_statement_id' => $statement->id,
            'kind' => 'deduction',
            'code' => 'manual_adjustment',
            'label' => 'Keterlambatan',
            'source' => 'manual',
            'amount' => 50000,
        ]);

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/adjustments", [
            'kind' => 'earning',
            'label' => 'Bonus proyek',
            'amount' => 100000,
            'explanation' => 'Bonus penyelesaian proyek gudang.',
        ])->assertOk();

        $statement->refresh();
        $this->assertSame(6050000.0, (float) $statement->total_earnings);
        $this->assertSame(50000.0, (float) $statement->total_deductions);
        $this->assertSame(6000000.0, (float) $statement->net_salary);
        $this->assertContains('manual_adjustment', $statement->flags);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'salary_statement',
            'entity_id' => (string) $statement->id,
            'action' => 'salary.adjusted',
        ]);
    }

    public function test_adjustment_requires_an_explanation(): void
    {
        $statement = $this->draftStatement();

        $this->postJson(
            "/api/v1/hr/salary-statements/{$statement->id}/adjustments",
            $this->payload(['explanation' => '']),
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('explanation');

        $this->assertDatabaseCount('salary_components', 3);
    }

    public function test_adjustment_rejects_non_positive_amount(): void
    {
        $statement = $this->draftStatement();

        $this->postJson(
            "/api/v1/hr/salary-statements/{$statement->id}/adjustments",
            $this->payload(['amount' => 0]),
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('salary_components', 3);
    }

    public function test_adjustment_rejects_negative_net_salary(): void
    {
        $statement = $this->draftStatement();

        $this->postJson(
            "/api/v1/hr/salary-statements/{$statement->id}/adjustments",
            $this->payload(['amount' => 6000000]),
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('salary_components', 3);
        $this->assertSame(5950000.0, (float) $statement->fresh()->net_salary);
    }

    public function test_adjustment_rejects_reviewed_statement(): void
    {
        $statement = $this->draftStatement(['status' => SalaryStatement::STATUS_REVIEWED]);

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/adjustments", $this->payload())
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'STATE_NOT_TRANSITIONABLE');
    }
}
