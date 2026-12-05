<?php

namespace App\Modules\Tasks\Contracts;

/**
 * Published contract: task submissions waiting for a review decision.
 */
interface PendingTaskReviewDirectory
{
    /**
     * @param  list<int>  $employeeIds
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     task_id: int,
     *     task_title: string,
     *     submitted_at: ?string
     * }>
     */
    public function pendingSubmissions(array $employeeIds): array;
}
