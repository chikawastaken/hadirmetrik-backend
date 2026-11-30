<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PayrollPublishTest extends TestCase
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
            'status' => PayrollPeriod::STATUS_APPROVED,
            'approved_at' => now(),
        ], $overrides));
    }

    private function statement(PayrollPeriod $period, ?User $user = null, array $overrides = []): SalaryStatement
    {
        $employee = $this->makeEmployeeRecord($user === null ? [] : ['user_id' => $user->id]);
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
            'status' => SalaryStatement::STATUS_REVIEWED,
            'flags' => [],
            'reviewed_at' => now(),
        ], $overrides));
    }

    public function test_publish_marks_period_and_statements_published(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $statement = $this->statement($period);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish", ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.statement_count', 1)
            ->assertJsonPath('data.notifications_queued', 0)
            ->assertJsonPath('data.replayed', false);

        $this->assertDatabaseHas('payroll_periods', ['id' => $period->id, 'status' => 'published']);
        $this->assertDatabaseHas('salary_statements', [
            'id' => $statement->id,
            'status' => 'published',
        ]);
        $this->assertNotNull($statement->fresh()->published_at);
    }

    public function test_publish_writes_publication_event_and_audit_log(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $this->statement($period);
        $key = (string) Str::uuid();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertOk();

        $this->assertDatabaseHas('salary_publication_events', [
            'payroll_period_id' => $period->id,
            'action' => 'period.published',
            'statement_count' => 1,
            'idempotency_key' => $key,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => 'payroll_period',
            'entity_id' => (string) $period->id,
            'action' => 'salary.published',
        ]);
    }

    public function test_publish_sends_one_salary_notification_per_employee_with_user_account(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $user = $this->makeEmployeeUser();
        $this->statement($period, $user);
        $this->statement($period);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.statement_count', 2)
            ->assertJsonPath('data.notifications_queued', 1);

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'category' => 'gaji',
            'title' => 'Slip gaji terbit',
            'push_status' => 'skipped',
        ]);
    }

    public function test_publish_replays_same_idempotency_key_without_duplicates(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $user = $this->makeEmployeeUser();
        $this->statement($period, $user);
        $key = (string) Str::uuid();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.replayed', false);

        $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.statement_count', 1)
            ->assertJsonPath('data.notifications_queued', 0);

        $this->assertDatabaseCount('salary_publication_events', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_publish_requires_approved_period(): void
    {
        $this->actingAsHr();
        $period = $this->period(['status' => PayrollPeriod::STATUS_DRAFT]);
        $this->statement($period);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');
    }

    public function test_publish_rejects_period_with_draft_statements(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $this->statement($period, null, ['status' => SalaryStatement::STATUS_DRAFT]);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');

        $this->assertDatabaseHas('payroll_periods', ['id' => $period->id, 'status' => 'approved']);
    }

    public function test_publish_requires_idempotency_key_uuid(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $this->statement($period);

        $this->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');

        $this->withHeader('Idempotency-Key', 'not-a-uuid')
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_publish_rejects_second_key_for_published_period(): void
    {
        $this->actingAsHr();
        $period = $this->period();
        $this->statement($period);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertOk();

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('errors.code.0', 'STATE_NOT_TRANSITIONABLE');
    }
}
