<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function asHr(): void
    {
        Sanctum::actingAs($this->makeHrUser());
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function assignedEmployee(?int $divisionId = null): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord([
            'user_id' => $user->id,
            'division_id' => $divisionId,
        ]);
        $shift = $this->makeShift(['start_time' => '08:00:00', 'end_time' => '17:00:00']);

        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
        ]);

        return [$employee, $user];
    }

    private function clock(int $userId, string $date, string $time, ?string $out = null, string $status = 'synced'): ClockRecord
    {
        return ClockRecord::create([
            'user_id' => $userId,
            'date' => $date,
            'clock_in' => CarbonImmutable::parse($date.' '.$time, 'Asia/Jakarta')->utc(),
            'clock_out' => $out === null
                ? null
                : CarbonImmutable::parse($date.' '.$out, 'Asia/Jakarta')->utc(),
            'status' => $status,
        ]);
    }

    private function approveLeave(int $employeeId, string $date): void
    {
        AdministrativeRequest::create([
            'employee_id' => $employeeId,
            'request_type' => 'cuti',
            'category' => 'tahunan',
            'start_date' => $date,
            'end_date' => $date,
            'day_portion' => 'full',
            'day_count' => 1,
            'reason' => 'Keperluan keluarga.',
            'status' => 'approved',
            'submitted_at' => now(),
            'decided_at' => now(),
        ]);
    }

    private function seedDivision(int $divisionId): array
    {
        [$onTime, $onTimeUser] = $this->assignedEmployee($divisionId);
        [$late, $lateUser] = $this->assignedEmployee($divisionId);
        [$onLeave] = $this->assignedEmployee($divisionId);
        [$absent] = $this->assignedEmployee($divisionId);

        $this->clock($onTimeUser->id, '2026-12-07', '08:00:00', '17:00:00');
        $this->clock($lateUser->id, '2026-12-07', '08:10:00');
        $this->approveLeave($onLeave->id, '2026-12-07');

        return [$onTime, $late, $onLeave, $absent];
    }

    public function test_returns_summary_for_a_division(): void
    {
        $division = $this->makeDivision(['name' => 'Operasional']);
        $this->seedDivision($division->id);
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/summary?date=2026-12-07&division_id='.$division->id)
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-07')
            ->assertJsonPath('data.division_id', $division->id)
            ->assertJsonPath('data.total_employees', 4)
            ->assertJsonPath('data.present', 2)
            ->assertJsonPath('data.late', 1)
            ->assertJsonPath('data.absent', 1)
            ->assertJsonPath('data.on_leave', 1)
            ->assertJsonPath('data.not_checked_out', 1);
    }

    public function test_division_filter_excludes_other_divisions(): void
    {
        $a = $this->makeDivision(['name' => 'Operasional']);
        $b = $this->makeDivision(['name' => 'Keuangan']);
        $this->seedDivision($a->id);
        $this->assignedEmployee($b->id);
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/summary?date=2026-12-07&division_id='.$b->id)
            ->assertOk()
            ->assertJsonPath('data.total_employees', 1)
            ->assertJsonPath('data.present', 0)
            ->assertJsonPath('data.absent', 1);
    }

    public function test_pending_sync_counts_as_present_and_weekend_is_not_absent(): void
    {
        $division = $this->makeDivision();
        [$working, $workingUser] = $this->assignedEmployee($division->id);
        $this->assignedEmployee($division->id);
        $this->clock($workingUser->id, '2026-12-05', '08:00:00', null, 'pending_sync');
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/summary?date=2026-12-05&division_id='.$division->id)
            ->assertOk()
            ->assertJsonPath('data.total_employees', 2)
            ->assertJsonPath('data.present', 1)
            ->assertJsonPath('data.absent', 0);
    }

    public function test_defaults_to_today_and_rejects_invalid_input(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('data.date', '2026-12-07');

        $this->getJson('/api/v1/hr/dashboard/summary?date=2026-13-01')
            ->assertStatus(422);

        $this->getJson('/api/v1/hr/dashboard/summary?division_id=999')
            ->assertStatus(422);
    }

    public function test_employee_role_is_forbidden(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());

        $this->getJson('/api/v1/hr/dashboard/summary')->assertForbidden();
    }
}
