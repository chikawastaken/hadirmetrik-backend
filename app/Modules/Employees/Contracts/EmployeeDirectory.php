<?php

namespace App\Modules\Employees\Contracts;

use App\Modules\Employees\Contracts\Data\EmployeeSummary;

/**
 * Published contract: read access to HR employee records.
 */
interface EmployeeDirectory
{
    public function findByEmployeeNumber(string $employeeNumber): ?EmployeeSummary;

    public function findByUserId(int $userId): ?EmployeeSummary;

    public function findById(int $id): ?EmployeeSummary;

    /**
     * @param  list<int>  $ids
     * @return list<EmployeeSummary>
     */
    public function findActiveByIds(array $ids): array;

    /**
     * @return list<EmployeeSummary>
     */
    public function activeEmployees(): array;

    /**
     * @return list<int>
     */
    public function activeEmployeeIdsInDivision(int $divisionId): array;
}
