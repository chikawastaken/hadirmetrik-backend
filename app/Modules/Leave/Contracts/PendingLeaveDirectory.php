<?php

namespace App\Modules\Leave\Contracts;

/**
 * Published contract: cuti/izin requests that still need an approval decision.
 */
interface PendingLeaveDirectory
{
    /**
     * @param  list<int>  $employeeIds
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     request_type: string,
     *     category: ?string,
     *     start_date: string,
     *     end_date: string,
     *     submitted_at: ?string
     * }>
     */
    public function pendingRequests(array $employeeIds): array;
}
