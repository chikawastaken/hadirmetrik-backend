<?php

namespace App\Modules\Attendance\Contracts;

/**
 * Published contract: read late-arrival days for an employee in a date range.
 */
interface LateArrivalDirectory
{
    /**
     * @return list<string> ISO dates (Y-m-d) where the employee checked in
     *                      after the assigned shift start plus grace.
     */
    public function lateDatesFor(int $employeeId, string $from, string $to): array;
}
