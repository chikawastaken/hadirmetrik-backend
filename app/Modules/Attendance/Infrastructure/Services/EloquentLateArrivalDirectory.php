<?php

namespace App\Modules\Attendance\Infrastructure\Services;

use App\Modules\Attendance\Contracts\LateArrivalDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Employees\Contracts\EmployeeScheduleDirectory;
use Carbon\CarbonImmutable;

final class EloquentLateArrivalDirectory implements LateArrivalDirectory
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
        private readonly EmployeeScheduleDirectory $schedules,
    ) {}

    public function lateDatesFor(int $employeeId, string $from, string $to): array
    {
        $employee = $this->employees->findById($employeeId);

        if ($employee?->userId === null) {
            return [];
        }

        $records = ClockRecord::query()
            ->where('user_id', $employee->userId)
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('clock_in')
            ->orderBy('clock_in')
            ->get();

        if ($records->isEmpty()) {
            return [];
        }

        $graceMinutes = (int) config('hadirmetrik.payroll.late_grace_minutes', 5);
        $lateDates = [];
        $seenDates = [];

        foreach ($records as $record) {
            $date = substr((string) $record->date, 0, 10);

            if (isset($seenDates[$date])) {
                continue;
            }

            $seenDates[$date] = true;

            $shift = $this->schedules->shiftOn($employee->id, $date);

            if ($shift === null) {
                continue;
            }

            $timezone = $shift->timezone !== '' ? $shift->timezone : config('app.timezone');

            $clockIn = CarbonImmutable::parse($record->clock_in)->setTimezone($timezone);
            $shiftStart = CarbonImmutable::parse($date.' '.$shift->startTime, $timezone);

            if ($clockIn->greaterThan($shiftStart->addMinutes($graceMinutes))) {
                $lateDates[] = $date;
            }
        }

        return $lateDates;
    }
}
