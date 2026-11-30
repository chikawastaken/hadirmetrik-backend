<?php

namespace App\Modules\Leave\Contracts;

use App\Modules\Leave\Contracts\Data\ApprovedOvertime;

/**
 * Published contract: approved overtime entries for payroll generation.
 */
interface ApprovedOvertimeDirectory
{
    /**
     * @return list<ApprovedOvertime>
     */
    public function approvedOvertimeFor(int $employeeId, string $fromDate, string $toDate): array;
}
