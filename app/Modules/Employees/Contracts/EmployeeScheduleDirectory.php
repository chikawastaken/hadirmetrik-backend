<?php

namespace App\Modules\Employees\Contracts;

use App\Modules\Employees\Contracts\Data\ScheduledShift;

/**
 * Published contract: read the shift scheduled for an employee on a date.
 */
interface EmployeeScheduleDirectory
{
    public function shiftOn(int $employeeId, string $date): ?ScheduledShift;
}
