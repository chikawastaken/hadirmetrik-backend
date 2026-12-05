<?php

namespace App\Modules\Attendance\Infrastructure\Services;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Contracts\Data\EmployeeSummary;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Employees\Contracts\EmployeeScheduleDirectory;
use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class EloquentAttendanceReportDirectory implements AttendanceReportDirectory
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
        private readonly EmployeeScheduleDirectory $schedules,
        private readonly ApprovedLeaveDirectory $leaves,
    ) {}

    public function dailyCounts(array $employeeIds, string $from, string $to): array
    {
        if ($employeeIds === []) {
            return [];
        }

        /** @var Collection<int, EmployeeSummary> $employees */
        $employees = collect($this->employees->findActiveByIds($employeeIds))->keyBy('id');
        $employeeByUserId = $this->employeeIdsByUserId($employees);

        $presence = $this->presenceByEmployeeAndDate($employeeByUserId, $from, $to);
        $leaveLookup = $this->leaveLookup($employeeIds, $from, $to);

        $workingDays = (array) config('hadirmetrik.payroll.working_days', [1, 2, 3, 4, 5]);
        $graceMinutes = (int) config('hadirmetrik.payroll.late_grace_minutes', 5);
        $defaultTimezone = (string) config('app.timezone');

        $rows = [];
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        while ($cursor->lessThanOrEqualTo($end)) {
            $date = $cursor->toDateString();
            $isWorkingDay = in_array($cursor->dayOfWeek, $workingDays, true);
            $shifts = $this->schedules->shiftsOn($employeeIds, $date);

            $counts = [
                'date' => $date,
                'present' => 0,
                'late' => 0,
                'absent' => 0,
                'on_leave' => 0,
                'not_checked_out' => 0,
            ];

            foreach ($employeeIds as $employeeId) {
                $employee = $employees->get($employeeId);

                if (! $employee instanceof EmployeeSummary) {
                    continue;
                }

                $record = $presence[$employeeId.'|'.$date] ?? null;

                if ($record !== null) {
                    $counts['present']++;

                    if (! $record['checked_out']) {
                        $counts['not_checked_out']++;
                    }

                    $shift = $shifts[$employeeId] ?? null;

                    if ($shift !== null) {
                        $timezone = $shift->timezone !== '' ? $shift->timezone : $defaultTimezone;
                        $clockIn = $record['clock_in']->setTimezone($timezone);
                        $shiftStart = CarbonImmutable::parse($date.' '.$shift->startTime, $timezone);

                        if ($clockIn->greaterThan($shiftStart->addMinutes($graceMinutes))) {
                            $counts['late']++;
                        }
                    }

                    continue;
                }

                if (! $isWorkingDay) {
                    continue;
                }

                if ($employee->employmentStart !== null && $date < $employee->employmentStart) {
                    continue;
                }

                if (isset($leaveLookup[$employeeId.'|'.$date])) {
                    $counts['on_leave']++;

                    continue;
                }

                if (! isset($shifts[$employeeId])) {
                    continue;
                }

                $counts['absent']++;
            }

            $rows[] = $counts;
            $cursor = $cursor->addDay();
        }

        return $rows;
    }

    public function pendingCorrections(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $employees = collect($this->employees->findActiveByIds($employeeIds));
        $employeeByUserId = $this->employeeIdsByUserId($employees);

        $records = ClockRecord::query()
            ->whereIn('user_id', array_keys($employeeByUserId))
            ->where('status', 'pending_review')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $rows = [];

        foreach ($records as $record) {
            $employeeId = $employeeByUserId[$record->user_id] ?? null;

            if ($employeeId === null) {
                continue;
            }

            $rows[] = [
                'id' => $record->id,
                'employee_id' => $employeeId,
                'date' => substr((string) $record->date, 0, 10),
                'clock_in' => $record->clock_in?->toIso8601String(),
                'correction_reason' => $record->correction_reason,
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, EmployeeSummary>  $employees
     * @return array<int, int>
     */
    private function employeeIdsByUserId(Collection $employees): array
    {
        $map = [];

        foreach ($employees as $employee) {
            if ($employee->userId !== null) {
                $map[$employee->userId] = $employee->id;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $employeeByUserId
     * @return array<string, array{clock_in: CarbonImmutable, checked_out: bool}>
     */
    private function presenceByEmployeeAndDate(array $employeeByUserId, string $from, string $to): array
    {
        $records = ClockRecord::query()
            ->whereIn('user_id', array_keys($employeeByUserId))
            ->whereBetween('date', [$from, $to])
            ->where('status', '!=', 'rejected')
            ->whereNotNull('clock_in')
            ->orderBy('clock_in')
            ->get();

        $presence = [];

        foreach ($records as $record) {
            $employeeId = $employeeByUserId[$record->user_id] ?? null;

            if ($employeeId === null) {
                continue;
            }

            $date = substr((string) $record->date, 0, 10);
            $key = $employeeId.'|'.$date;

            if (! isset($presence[$key])) {
                $presence[$key] = [
                    'clock_in' => CarbonImmutable::parse($record->clock_in),
                    'checked_out' => false,
                ];
            }

            if ($record->clock_out !== null) {
                $presence[$key]['checked_out'] = true;
            }
        }

        return $presence;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<string, true>
     */
    private function leaveLookup(array $employeeIds, string $from, string $to): array
    {
        $lookup = [];

        foreach ($this->leaves->approvedDatesByEmployee($employeeIds, $from, $to) as $employeeId => $dates) {
            foreach ($dates as $date) {
                $lookup[$employeeId.'|'.$date] = true;
            }
        }

        return $lookup;
    }
}
