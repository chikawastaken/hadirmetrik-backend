<?php

namespace App\Modules\Attendance\Contracts;

/**
 * Published contract: aggregated attendance data for HR dashboards.
 */
interface AttendanceReportDirectory
{
    /**
     * One entry per calendar day from $from to $to, inclusive.
     *
     * @param  list<int>  $employeeIds
     * @return list<array{
     *     date: string,
     *     present: int,
     *     late: int,
     *     absent: int,
     *     on_leave: int,
     *     not_checked_out: int
     * }>
     */
    public function dailyCounts(array $employeeIds, string $from, string $to): array;

    /**
     * @param  list<int>  $employeeIds
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     date: string,
     *     clock_in: ?string,
     *     correction_reason: ?string
     * }>
     */
    public function pendingCorrections(array $employeeIds): array;
}
