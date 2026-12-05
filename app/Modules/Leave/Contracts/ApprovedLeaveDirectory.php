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

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, list<string>> employee id => ISO dates (Y-m-d); missing keys mean none
     */
    public function approvedDatesByEmployee(array $employeeIds, string $from, string $to): array;
}
