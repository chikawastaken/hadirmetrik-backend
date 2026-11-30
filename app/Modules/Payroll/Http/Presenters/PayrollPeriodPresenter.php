<?php

namespace App\Modules\Payroll\Http\Presenters;

use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;

final class PayrollPeriodPresenter
{
    /**
     * @return array<string, mixed>
     */
    public function period(PayrollPeriod $period): array
    {
        $statementCount = $period->getAttribute('statement_count');

        if ($statementCount === null) {
            $statementCount = $period->statements()
                ->whereNotIn('status', [
                    SalaryStatement::STATUS_SUPERSEDED,
                    SalaryStatement::STATUS_CANCELLED,
                ])
                ->count();
        }

        return [
            'id' => $period->id,
            'period' => $period->period,
            'starts_on' => $period->starts_on?->toDateString(),
            'ends_on' => $period->ends_on?->toDateString(),
            'pay_date' => $period->pay_date?->toDateString(),
            'status' => $period->status,
            'approved_at' => $period->approved_at?->toIso8601String(),
            'published_at' => $period->published_at?->toIso8601String(),
            'statement_count' => (int) $statementCount,
        ];
    }
}
