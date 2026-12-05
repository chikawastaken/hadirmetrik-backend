<?php

namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class AttendanceReportDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    /**
     * @return array{0: Employee, 1: User}
     */
    private function assignedEmployee(array $attributes = []): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord(array_merge(['user_id' => $user->id], $attributes));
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

    private function approveLeave(int $employeeId, string $start, string $end): void
    {
        AdministrativeRequest::create([
            'employee_id' => $employeeId,
            'request_type' => 'cuti',
            'category' => 'tahunan',
            'start_date' => $start,
            'end_date' => $end,
            'day_portion' => 'full',
            'day_count' => 1,
            'reason' => 'Keperluan keluarga.',
            'status' => 'approved',
            'submitted_at' => now(),
            'decided_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, int|string>>  $rows
     * @return array<string, int|string>
     */
    private function day(array $rows, string $date): array
    {
        $row = collect($rows)->firstWhere('date', $date);

        $this->assertIsArray($row, "Missing report row for {$date}.");

        return $row;
    }

    public function test_daily_counts_cover_present_late_absent_on_leave_and_not_checked_out(): void
    {
        [$onTime, $onTimeUser] = $this->assignedEmployee();
        [$late, $lateUser] = $this->assignedEmployee();
        [$absent] = $this->assignedEmployee();
        [$onLeave] = $this->assignedEmployee();

        $this->clock($onTimeUser->id, '2026-12-07', '08:00:00', '17:00:00');
        $this->clock($onTimeUser->id, '2026-12-08', '08:00:00', '17:00:00');
        $this->clock($lateUser->id, '2026-12-07', '08:10:00');
        $this->approveLeave($onLeave->id, '2026-12-07', '2026-12-07');

        $rows = app(AttendanceReportDirectory::class)
            ->dailyCounts([$onTime->id, $late->id, $absent->id, $onLeave->id], '2026-12-07', '2026-12-09');

        $monday = $this->day($rows, '2026-12-07');
        $this->assertSame(2, $monday['present']);
        $this->assertSame(1, $monday['late']);
        $this->assertSame(1, $monday['absent']);
        $this->assertSame(1, $monday['on_leave']);
        $this->assertSame(1, $monday['not_checked_out']);

        $tuesday = $this->day($rows, '2026-12-08');
        $this->assertSame(1, $tuesday['present']);
        $this->assertSame(0, $tuesday['late']);
        $this->assertSame(3, $tuesday['absent']);
        $this->assertSame(0, $tuesday['on_leave']);

        $wednesday = $this->day($rows, '2026-12-09');
        $this->assertSame(0, $wednesday['present']);
        $this->assertSame(4, $wednesday['absent']);
    }

    public function test_pending_sync_counts_as_present(): void
    {
        [$employee, $user] = $this->assignedEmployee();
        $this->clock($user->id, '2026-12-07', '08:00:00', null, 'pending_sync');

        $rows = app(AttendanceReportDirectory::class)->dailyCounts([$employee->id], '2026-12-07', '2026-12-07');

        $this->assertSame(1, $rows[0]['present']);
    }

    public function test_grace_boundary_is_not_late_but_one_second_after_is(): void
    {
        [$onBoundary, $boundaryUser] = $this->assignedEmployee();
        [$afterGrace, $afterUser] = $this->assignedEmployee();
        $this->clock($boundaryUser->id, '2026-12-07', '08:05:00');
        $this->clock($afterUser->id, '2026-12-07', '08:05:01');

        $rows = app(AttendanceReportDirectory::class)
            ->dailyCounts([$onBoundary->id, $afterGrace->id], '2026-12-07', '2026-12-07');

        $this->assertSame(2, $rows[0]['present']);
        $this->assertSame(1, $rows[0]['late']);
    }

    public function test_duplicate_records_count_once_and_use_the_earliest_clock_in(): void
    {
        [$employee, $user] = $this->assignedEmployee();
        $this->clock($user->id, '2026-12-07', '08:01:00');
        $this->clock($user->id, '2026-12-07', '08:10:00', '17:00:00');

        $rows = app(AttendanceReportDirectory::class)->dailyCounts([$employee->id], '2026-12-07', '2026-12-07');

        $this->assertSame(1, $rows[0]['present']);
        $this->assertSame(0, $rows[0]['late']);
        $this->assertSame(0, $rows[0]['not_checked_out']);
    }

    public function test_weekend_clock_in_is_present_but_never_absent(): void
    {
        [$working, $workingUser] = $this->assignedEmployee();
        [$off] = $this->assignedEmployee();
        $this->clock($workingUser->id, '2026-12-05', '08:00:00');

        $rows = app(AttendanceReportDirectory::class)
            ->dailyCounts([$working->id, $off->id], '2026-12-05', '2026-12-05');

        $this->assertSame(1, $rows[0]['present']);
        $this->assertSame(0, $rows[0]['absent']);
    }

    public function test_employee_without_shift_is_neither_late_nor_absent(): void
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord(['user_id' => $user->id]);
        $this->clock($user->id, '2026-12-07', '09:00:00');

        $rows = app(AttendanceReportDirectory::class)->dailyCounts([$employee->id], '2026-12-07', '2026-12-07');

        $this->assertSame(1, $rows[0]['present']);
        $this->assertSame(0, $rows[0]['late']);
        $this->assertSame(0, $rows[0]['absent']);
    }

    public function test_clock_in_wins_over_approved_leave(): void
    {
        [$employee, $user] = $this->assignedEmployee();
        $this->approveLeave($employee->id, '2026-12-07', '2026-12-08');
        $this->clock($user->id, '2026-12-07', '08:00:00');

        $rows = app(AttendanceReportDirectory::class)
            ->dailyCounts([$employee->id], '2026-12-07', '2026-12-08');

        $monday = $this->day($rows, '2026-12-07');
        $this->assertSame(1, $monday['present']);
        $this->assertSame(0, $monday['on_leave']);

        $tuesday = $this->day($rows, '2026-12-08');
        $this->assertSame(0, $tuesday['present']);
        $this->assertSame(1, $tuesday['on_leave']);
    }

    public function test_rejected_clock_record_is_not_present(): void
    {
        [$employee, $user] = $this->assignedEmployee();
        $this->clock($user->id, '2026-12-07', '08:00:00', null, 'rejected');

        $rows = app(AttendanceReportDirectory::class)->dailyCounts([$employee->id], '2026-12-07', '2026-12-07');

        $this->assertSame(0, $rows[0]['present']);
        $this->assertSame(1, $rows[0]['absent']);
    }

    public function test_pending_corrections_maps_user_to_employee_and_skips_unknown_users(): void
    {
        [$employee, $user] = $this->assignedEmployee();
        $record = $this->clock($user->id, '2026-12-04', '08:00:00');
        $record->update(['status' => 'pending_review', 'correction_reason' => 'Lupa clock-out']);

        $unknown = $this->makeEmployeeUser();
        $this->clock($unknown->id, '2026-12-04', '08:00:00', null, 'pending_review');

        $rows = app(AttendanceReportDirectory::class)->pendingCorrections([$employee->id]);

        $this->assertCount(1, $rows);
        $this->assertSame($employee->id, $rows[0]['employee_id']);
        $this->assertSame('2026-12-04', $rows[0]['date']);
        $this->assertSame('Lupa clock-out', $rows[0]['correction_reason']);
        $this->assertNotNull($rows[0]['clock_in']);
    }

    public function test_empty_employee_list_returns_empty(): void
    {
        $directory = app(AttendanceReportDirectory::class);

        $this->assertSame([], $directory->dailyCounts([], '2026-12-07', '2026-12-07'));
        $this->assertSame([], $directory->pendingCorrections([]));
    }
}
