<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

final class SalaryStatementPdfController extends Controller
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
    ) {}

    public function download(int $id): Response
    {
        $statement = SalaryStatement::query()
            ->with(['period', 'components'])
            ->find($id);

        if ($statement === null || $statement->status !== SalaryStatement::STATUS_PUBLISHED) {
            throw new StatementNotFound;
        }

        $employee = $this->employees->findById($statement->employee_id);

        if ($employee === null) {
            throw new StatementNotFound;
        }

        $components = $statement->components->sortBy('sort_order')->values();

        $pdf = Pdf::loadView('payroll.salary-statement', [
            'statement' => $statement,
            'period' => $statement->period,
            'employee' => $employee,
            'earnings' => $components->where('kind', SalaryComponent::KIND_EARNING)->values(),
            'deductions' => $components->where('kind', SalaryComponent::KIND_DEDUCTION)->values(),
        ])->setPaper('a4');

        return $pdf->download('slip-gaji-'.$statement->period->period.'.pdf');
    }
}
