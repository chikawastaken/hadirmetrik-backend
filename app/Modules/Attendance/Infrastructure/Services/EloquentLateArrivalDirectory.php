<?php

namespace App\Modules\Attendance\Infrastructure\Services;

use App\Modules\Attendance\Contracts\LateArrivalDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use Carbon\CarbonImmutable;

final class EloquentLateArrivalDirectory implements LateArrivalDirectory
{
    public function lateDatesFor(int $employeeId, string $from, string $to): array
    {
        $employee = Employee::query()->find($employeeId);

        if ($employee?->user_id === null) {
            return [];
        }

        $records = ClockRecord::query()
            ->where('user_id', $employee->user_id)
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('clock_in')
            ->orderBy('clock_in')
            ->get();

        if ($records->isEmpty()) {
            return [];
        }

        $assignments = EmployeeShiftAssignment::query()
            ->with('shift')
            ->where('employee_id', $employee->id)
            ->whereDate('effective_from', '<=', $to)
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $from))
            ->orderByDesc('effective_from')
            ->get();

        if ($assignments->isEmpty()) {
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

            $assignment = $assignments->first(fn (EmployeeShiftAssignment $candidate): bool => $candidate->effective_from->toDateString() <= $date
                && ($candidate->effective_to === null || $candidate->effective_to->toDateString() >= $date));

            if ($assignment?->shift === null) {
                continue;
            }

            $timezone = $assignment->shift->timezone ?: config('app.timezone');

            $clockIn = CarbonImmutable::parse($record->clock_in)->setTimezone($timezone);
            $shiftStart = CarbonImmutable::parse($date.' '.$assignment->shift->start_time, $timezone);

            if ($clockIn->greaterThan($shiftStart->addMinutes($graceMinutes))) {
                $lateDates[] = $date;
            }
        }

        return $lateDates;
    }
}
