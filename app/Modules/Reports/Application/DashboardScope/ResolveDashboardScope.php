<?php

namespace App\Modules\Reports\Application\DashboardScope;

use App\Modules\Employees\Contracts\EmployeeDirectory;

final class ResolveDashboardScope
{
    public function __construct(private readonly EmployeeDirectory $employees) {}

    public function execute(?int $divisionId): DashboardScope
    {
        $employees = $divisionId === null
            ? $this->employees->activeEmployees()
            : $this->employees->findActiveByIds(
                $this->employees->activeEmployeeIdsInDivision($divisionId),
            );

        $ids = [];
        $byId = [];

        foreach ($employees as $employee) {
            $ids[] = $employee->id;
            $byId[$employee->id] = $employee;
        }

        sort($ids);

        return new DashboardScope($ids, $byId);
    }
}
