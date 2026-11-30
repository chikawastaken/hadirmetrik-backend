<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Http\Presenters\PayrollPeriodPresenter;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;

final class HrPayrollPeriodController extends Controller
{
    public function __construct(
        private readonly PayrollPeriodPresenter $presenter,
    ) {}

    public function index(): ApiResponse
    {
        $periods = PayrollPeriod::query()
            ->withCount(['statements as statement_count' => function ($query): void {
                $query->whereNotIn('status', [
                    SalaryStatement::STATUS_SUPERSEDED,
                    SalaryStatement::STATUS_CANCELLED,
                ]);
            }])
            ->orderByDesc('period')
            ->get();

        return ApiResponse::success([
            'periods' => $periods
                ->map(fn (PayrollPeriod $period): array => $this->presenter->period($period))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', 'unique:payroll_periods,period'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'pay_date' => ['nullable', 'date'],
        ]);

        $period = PayrollPeriod::create([
            'period' => $validated['period'],
            'starts_on' => $validated['starts_on'],
            'ends_on' => $validated['ends_on'],
            'pay_date' => $validated['pay_date'] ?? PayrollPeriod::defaultPayDate($validated['period']),
            'status' => PayrollPeriod::STATUS_DRAFT,
        ]);

        return ApiResponse::success(
            ['period' => $this->presenter->period($period)],
            'Periode penggajian dibuat.',
            201,
        );
    }
}
