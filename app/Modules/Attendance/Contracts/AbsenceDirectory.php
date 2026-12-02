<?php

namespace App\Modules\Attendance\Contracts;

/**
 * Published contract: working days where an employee had no clock-in.
 */
interface AbsenceDirectory
{
    /**
     * @return list<string> ISO dates (Y-m-d) of unexcused absences.
     */
    public function absentDatesFor(int $employeeId, string $from, string $to): array;
}
