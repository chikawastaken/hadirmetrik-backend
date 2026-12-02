<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Http\Presenters\SalaryStatementPresenter;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

final class EmployeeSalaryStatementController extends Controller
{
    public function __construct(
        private readonly EmployeeDirectory $employees,
        private readonly SalaryStatementPresenter $presenter,
    ) {}

    public function index(Request $request): ApiResponse
    {
        $employee = $this->employees->findByUserId((int) $request->user()->getAuthIdentifier());

        if ($employee === null) {
            return ApiResponse::success(['statements' => []]);
        }

        $statements = SalaryStatement::query()
            ->with('period')
            ->join('payroll_periods', 'payroll_periods.id', '=', 'salary_statements.payroll_period_id')
            ->where('salary_statements.employee_id', $employee->id)
            ->where('salary_statements.status', SalaryStatement::STATUS_PUBLISHED)
            ->orderByDesc('payroll_periods.period')
            ->select('salary_statements.*')
            ->get();

        return ApiResponse::success([
            'statements' => $statements
                ->map(fn (SalaryStatement $statement): array => $this->presenter->summary($statement))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, int $id): ApiResponse
    {
        $employee = $this->employees->findByUserId((int) $request->user()->getAuthIdentifier());

        if ($employee === null) {
            throw new StatementNotFound;
        }

        $statement = SalaryStatement::query()
            ->with(['period', 'components'])
            ->where('employee_id', $employee->id)
            ->where('status', SalaryStatement::STATUS_PUBLISHED)
            ->find($id);

        if ($statement === null) {
            throw new StatementNotFound;
        }

        return ApiResponse::success(['statement' => $this->presenter->detail($statement)]);
    }

    public function pdf(Request $request, int $id): ApiResponse
    {
        $employee = $this->employees->findByUserId((int) $request->user()->getAuthIdentifier());

        if ($employee === null) {
            throw new StatementNotFound;
        }

        $statement = SalaryStatement::query()
            ->where('employee_id', $employee->id)
            ->where('status', SalaryStatement::STATUS_PUBLISHED)
            ->find($id);

        if ($statement === null) {
            throw new StatementNotFound;
        }

        $expiresAt = now()->addMinutes(10);

        return ApiResponse::success([
            'url' => URL::temporarySignedRoute(
                'salary-statements.pdf.download',
                $expiresAt,
                ['id' => $statement->id],
            ),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }
}
