<?php

namespace App\Modules\Attendance\Infrastructure\Services;

use App\Modules\Attendance\Contracts\AbsenceDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Employees\Contracts\EmployeeScheduleDirectory;
use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use Carbon\CarbonImmutable;

final class EloquentAbsenceDirectory implements AbsenceDirectory
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
        private readonly EmployeeScheduleDirectory $schedules,
        private readonly ApprovedLeaveDirectory $leaves,
    ) {}

    public function absentDatesFor(int $employeeId, string $from, string $to): array
    {
        $employee = $this->employees->findById($employeeId);

        if ($employee?->userId === null) {
            return [];
        }

        $workingDays = (array) config('hadirmetrik.payroll.working_days', [1, 2, 3, 4, 5]);
        $approvedLeave = array_flip($this->leaves->approvedDatesFor($employeeId, $from, $to));
        $clockedDates = ClockRecord::query()
            ->where('user_id', $employee->userId)
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('clock_in')
            ->pluck('date')
            ->map(fn ($date): string => substr((string) $date, 0, 10))
            ->flip();

        $absent = [];
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        while ($cursor->lessThanOrEqualTo($end)) {
            $date = $cursor->toDateString();
            $isWorkingDay = in_array($cursor->dayOfWeek, $workingDays, true);
            $cursor = $cursor->addDay();

            if (! $isWorkingDay) {
                continue;
            }

            if ($employee->employmentStart !== null && $date < $employee->employmentStart) {
                continue;
            }

            if (isset($approvedLeave[$date]) || isset($clockedDates[$date])) {
                continue;
            }

            if ($this->schedules->shiftOn($employeeId, $date) === null) {
                continue;
            }

            $absent[] = $date;
        }

        return $absent;
    }
}
