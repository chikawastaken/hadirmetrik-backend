<?php

namespace App\Modules\Employees\Infrastructure\Services;

use App\Modules\Employees\Contracts\Data\ScheduledShift;
use App\Modules\Employees\Contracts\EmployeeScheduleDirectory;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;

final class EloquentEmployeeScheduleDirectory implements EmployeeScheduleDirectory
{
    public function shiftOn(int $employeeId, string $date): ?ScheduledShift
    {
        $assignment = EmployeeShiftAssignment::query()
            ->with('shift')
            ->where('employee_id', $employeeId)
            ->whereDate('effective_from', '<=', $date)
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhereDate('effective_to', '>=', $date))
            ->orderByDesc('effective_from')
            ->first();

        if ($assignment?->shift === null) {
            return null;
        }

        return new ScheduledShift(
            $assignment->shift->id,
            $assignment->shift->name,
            (string) $assignment->shift->start_time,
            (string) $assignment->shift->end_time,
            (string) $assignment->shift->timezone,
            (bool) $assignment->shift->is_overnight,
        );
    }
}
