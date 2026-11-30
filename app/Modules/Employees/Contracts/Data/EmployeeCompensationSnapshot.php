<?php

namespace App\Modules\Employees\Contracts\Data;

final readonly class EmployeeCompensationSnapshot
{
    public function __construct(
        public int $id,
        public int $employeeId,
        public string $currency,
        public float $baseSalary,
        public float $transportAllowance,
        public float $mealAllowance,
    ) {}
}
