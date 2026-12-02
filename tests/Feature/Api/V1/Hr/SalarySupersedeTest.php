<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class SalarySupersedeTest extends TestCase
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
            'status' => PayrollPeriod::STATUS_PUBLISHED,
            'published_at' => now(),
        ], $overrides));
    }

    private function publishedStatement(?User $user = null, array $overrides = []): SalaryStatement
    {
        $employee = $this->makeEmployeeRecord($user === null ? [] : ['user_id' => $user->id]);
        $compensation = $this->makeCompensation($employee);
        $period = $this->period();

        $statement = SalaryStatement::create(array_merge([
            'payroll_period_id' => $period->id,
            'employee_id' => $employee->id,
            'employee_compensation_id' => $compensation->id,
            'version' => 1,
            'currency' => 'IDR',
            'total_earnings' => 5950000,
            'total_deductions' => 50000,
            'net_salary' => 5900000,
            'status' => SalaryStatement::STATUS_PUBLISHED,
            'flags' => ['late_deduction'],
            'published_at' => now(),
        ], $overrides));

        $statement->components()->createMany([
            [
                'kind' => 'earning',
                'code' => 'base_salary',
                'label' => 'Gaji Pokok',
                'amount' => 5000000,
                'source' => 'compensation',
                'sort_order' => 0,
            ],
            [
                'kind' => 'earning',
                'code' => 'transport',
                'label' => 'Tunjangan Transport',
                'amount' => 400000,
                'source' => 'compensation',
                'sort_order' => 1,
            ],
            [
                'kind' => 'earning',
                'code' => 'meal',
                'label' => 'Tunjangan Makan',
                'amount' => 550000,
                'source' => 'compensation',
                'sort_order' => 2,
            ],
            [
                'kind' => 'deduction',
                'code' => 'late_penalty',
                'label' => 'Potongan Keterlambatan',
                'explanation' => '2 hari × Rp 25.000',
                'quantity' => 2,
                'rate' => 25000,
                'amount' => 50000,
                'source' => 'attendance',
                'sort_order' => 3,
            ],
        ]);

        return $statement;
    }

    public function test_supersede_creates_a_draft_replacement_and_marks_the_old_statement_superseded(): void
    {
        $this->actingAsHr();
        $old = $this->publishedStatement();

        $response = $this->postJson("/api/v1/hr/salary-statements/{$old->id}/supersede")
            ->assertOk()
            ->assertJsonPath('data.statement.version', 2)
            ->assertJsonPath('data.statement.status', 'draft');

        $replacementId = (int) $response->json('data.statement.id');

        $this->assertNotSame($old->id, $replacementId);
        $this->assertDatabaseHas('salary_statements', [
            'id' => $old->id,
            'status' => 'superseded',
        ]);
        $this->assertDatabaseHas('salary_statements', [
            'id' => $replacementId,
            'version' => 2,
            'status' => 'draft',
            'supersedes_statement_id' => $old->id,
            'employee_id' => $old->employee_id,
            'payroll_period_id' => $old->payroll_period_id,
            'net_salary' => 5900000,
        ]);
        $this->assertSame(4, SalaryStatement::query()->findOrFail($replacementId)->components()->count());
        $this->assertDatabaseHas('salary_publication_events', [
            'payroll_period_id' => $old->payroll_period_id,
            'salary_statement_id' => $old->id,
            'action' => 'statement.superseded',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'salary_statement',
            'entity_id' => (string) $old->id,
            'action' => 'salary.superseded',
        ]);
    }

    public function test_supersede_rejects_a_statement_that_is_not_published(): void
    {
        $this->actingAsHr();
        $statement = $this->publishedStatement(null, ['status' => SalaryStatement::STATUS_DRAFT]);

        $this->postJson("/api/v1/hr/salary-statements/{$statement->id}/supersede")
            ->assertStatus(409);
    }

    public function test_supersede_rejects_a_statement_that_already_has_a_replacement(): void
    {
        $this->actingAsHr();
        $old = $this->publishedStatement();

        $this->postJson("/api/v1/hr/salary-statements/{$old->id}/supersede")->assertOk();

        $this->postJson("/api/v1/hr/salary-statements/{$old->id}/supersede")
            ->assertStatus(409);

        $this->assertDatabaseCount('salary_publication_events', 1);
    }

    public function test_hr_publishes_the_replacement_version_with_a_notification(): void
    {
        $this->actingAsHr();
        $user = $this->makeEmployeeUser();
        $old = $this->publishedStatement($user);

        $replacementId = (int) $this->postJson("/api/v1/hr/salary-statements/{$old->id}/supersede")
            ->assertOk()
            ->json('data.statement.id');

        $this->postJson("/api/v1/hr/salary-statements/{$replacementId}/review")->assertOk();

        $this->postJson("/api/v1/hr/salary-statements/{$replacementId}/publish")
            ->assertOk()
            ->assertJsonPath('data.statement.status', 'published')
            ->assertJsonPath('data.statement.version', 2);

        $this->assertDatabaseHas('salary_statements', [
            'id' => $replacementId,
            'status' => 'published',
        ]);
        $this->assertDatabaseHas('salary_publication_events', [
            'salary_statement_id' => $replacementId,
            'action' => 'statement.published',
        ]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'category' => 'gaji',
            'title' => 'Slip gaji diperbarui',
        ]);
    }

    public function test_employee_only_sees_the_replacement_after_it_is_published(): void
    {
        $this->actingAsHr();
        $user = $this->makeEmployeeUser();
        $old = $this->publishedStatement($user);

        $replacementId = (int) $this->postJson("/api/v1/hr/salary-statements/{$old->id}/supersede")
            ->assertOk()
            ->json('data.statement.id');

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/salary-statements')
            ->assertOk()
            ->assertJsonCount(0, 'data.statements');

        Sanctum::actingAs($this->makeHrUser());
        $this->postJson("/api/v1/hr/salary-statements/{$replacementId}/review")->assertOk();
        $this->postJson("/api/v1/hr/salary-statements/{$replacementId}/publish")->assertOk();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/salary-statements')
            ->assertOk()
            ->assertJsonCount(1, 'data.statements')
            ->assertJsonPath('data.statements.0.id', $replacementId)
            ->assertJsonPath('data.statements.0.version', 2);

        $this->getJson("/api/v1/salary-statements/{$old->id}")->assertNotFound();
    }
}
