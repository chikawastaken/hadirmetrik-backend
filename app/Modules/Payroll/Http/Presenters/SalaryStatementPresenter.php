<?php

namespace App\Modules\Payroll\Http\Presenters;

use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;

final class SalaryStatementPresenter
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(SalaryStatement $statement): array
    {
        $statement->loadMissing('period');
        $employee = $this->employees->findById($statement->employee_id);

        return [
            'id' => $statement->id,
            'period' => $statement->period?->period,
            'pay_date' => $statement->period?->pay_date?->toDateString(),
            'employee' => $employee === null ? null : [
                'id' => $employee->id,
                'name' => $employee->name,
                'employee_number' => $employee->employeeNumber,
                'division' => $employee->divisionName,
            ],
            'status' => $statement->status,
            'currency' => $statement->currency,
            'version' => $statement->version,
            'total_earnings' => $this->money($statement->total_earnings),
            'total_deductions' => $this->money($statement->total_deductions),
            'net_salary' => $this->money($statement->net_salary),
            'flags' => $statement->flags ?? [],
            'reviewed_at' => $statement->reviewed_at?->toIso8601String(),
            'published_at' => $statement->published_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(SalaryStatement $statement): array
    {
        $statement->loadMissing('components');

        $payload = $this->summary($statement);
        $components = $statement->components->sortBy('sort_order')->values();

        $payload['earnings'] = $components
            ->where('kind', SalaryComponent::KIND_EARNING)
            ->map(fn (SalaryComponent $component): array => $this->component($component))
            ->values()
            ->all();
        $payload['deductions'] = $components
            ->where('kind', SalaryComponent::KIND_DEDUCTION)
            ->map(fn (SalaryComponent $component): array => $this->component($component))
            ->values()
            ->all();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function component(SalaryComponent $component): array
    {
        return [
            'id' => $component->id,
            'kind' => $component->kind,
            'code' => $component->code,
            'label' => $component->label,
            'explanation' => $component->explanation,
            'quantity' => $component->quantity === null ? null : $this->money($component->quantity),
            'rate' => $component->rate === null ? null : $this->money($component->rate),
            'amount' => $this->money($component->amount),
            'source' => $component->source,
            'source_ref' => $component->source_ref,
            'sort_order' => $component->sort_order,
        ];
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
