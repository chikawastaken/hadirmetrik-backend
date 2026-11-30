<?php

namespace App\Modules\Employees\Infrastructure\Services;

use App\Modules\Employees\Contracts\Data\EmployeeCompensationSnapshot;
use App\Modules\Employees\Contracts\EmployeeCompensationDirectory;
use App\Modules\Employees\Infrastructure\Models\EmployeeCompensation;

final class EloquentEmployeeCompensationDirectory implements EmployeeCompensationDirectory
{
    public function activeFor(int $employeeId, string $onDate): ?EmployeeCompensationSnapshot
    {
        $compensation = EmployeeCompensation::query()
            ->where('employee_id', $employeeId)
            ->where('effective_from', '<=', $onDate)
            ->where(function ($query) use ($onDate): void {
                $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $onDate);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($compensation === null) {
            return null;
        }

        return new EmployeeCompensationSnapshot(
            $compensation->id,
            $compensation->employee_id,
            $compensation->currency,
            (float) $compensation->base_salary,
            (float) $compensation->transport_allowance,
            (float) $compensation->meal_allowance,
        );
    }
}
