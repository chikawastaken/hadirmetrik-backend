<?php

namespace App\Modules\Employees\Contracts;

use App\Modules\Employees\Contracts\Data\EmployeeCompensationSnapshot;

/**
 * Published contract: read the compensation package effective on a date.
 */
interface EmployeeCompensationDirectory
{
    public function activeFor(int $employeeId, string $onDate): ?EmployeeCompensationSnapshot;
}
