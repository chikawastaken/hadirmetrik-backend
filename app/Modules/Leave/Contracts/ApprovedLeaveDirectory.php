<?php

namespace App\Modules\Leave\Contracts;

/**
 * Published contract: dates covered by approved leave or permission requests.
 */
interface ApprovedLeaveDirectory
{
    /**
     * @return list<string> ISO dates (Y-m-d) covered by approved cuti/izin.
     */
    public function approvedDatesFor(int $employeeId, string $from, string $to): array;
}
