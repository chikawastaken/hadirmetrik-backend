<?php

namespace App\Modules\Reports\Application\DashboardScope;

use App\Modules\Employees\Contracts\Data\EmployeeSummary;

final readonly class DashboardScope
{
    /**
     * @param  list<int>  $ids
     * @param  array<int, EmployeeSummary>  $employees
     */
    public function __construct(
        public array $ids,
        public array $employees,
    ) {}
}
