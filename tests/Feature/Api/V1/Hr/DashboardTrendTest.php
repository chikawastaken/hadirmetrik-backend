<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Identity\Infrastructure\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class DashboardTrendTest extends TestCase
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

    private function clock(int $userId, string $date, string $time): ClockRecord
    {
        return ClockRecord::create([
            'user_id' => $userId,
            'date' => $date,
            'clock_in' => CarbonImmutable::parse($date.' '.$time, 'Asia/Jakarta')->utc(),
            'status' => 'synced',
        ]);
    }

    public function test_returns_one_point_per_calendar_day(): void
    {
        $division = $this->makeDivision();
        [$employee, $user] = $this->assignedEmployee($division->id);
        $this->clock($user->id, '2026-12-07', '08:00:00');
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/attendance-trend?from=2026-12-05&to=2026-12-07&division_id='.$division->id)
            ->assertOk()
            ->assertJsonPath('data.from', '2026-12-05')
            ->assertJsonPath('data.to', '2026-12-07')
            ->assertJsonCount(3, 'data.days')
            ->assertJsonPath('data.days.0.date', '2026-12-05')
            ->assertJsonPath('data.days.0.absent', 0)
            ->assertJsonPath('data.days.1.date', '2026-12-06')
            ->assertJsonPath('data.days.2.date', '2026-12-07')
            ->assertJsonPath('data.days.2.present', 1);
    }

    public function test_rejects_ranges_longer_than_31_days(): void
    {
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/attendance-trend?from=2026-11-01&to=2026-12-05')
            ->assertStatus(422)
            ->assertJsonPath('errors.to.0', 'Rentang maksimal 31 hari.');
    }

    public function test_rejects_from_after_to(): void
    {
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/attendance-trend?from=2026-12-08&to=2026-12-07')
            ->assertStatus(422);
    }

    public function test_defaults_to_today(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00:00', 'Asia/Jakarta'));
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/attendance-trend')
            ->assertOk()
            ->assertJsonPath('data.from', '2026-12-07')
            ->assertJsonPath('data.to', '2026-12-07')
            ->assertJsonCount(1, 'data.days');
    }
}
