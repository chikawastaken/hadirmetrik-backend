<?php

namespace App\Modules\Payroll\Application\ApprovePeriod;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Payroll\Application\Exceptions\PeriodNotFound;
use App\Modules\Payroll\Application\Exceptions\PeriodStateConflict;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;

final class ApprovePayrollPeriod
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(int $periodId, int $actorUserId): PayrollPeriod
    {
        return DB::transaction(function () use ($periodId, $actorUserId): PayrollPeriod {
            $period = PayrollPeriod::query()->find($periodId);

            if ($period === null) {
                throw new PeriodNotFound;
            }

            if (! in_array($period->status, [PayrollPeriod::STATUS_DRAFT, PayrollPeriod::STATUS_REVIEWED], true)) {
                throw new PeriodStateConflict('Periode ini sudah disetujui atau dipublikasikan.');
            }

            $statements = $period->statements()
                ->whereNotIn('status', [SalaryStatement::STATUS_SUPERSEDED, SalaryStatement::STATUS_CANCELLED])
                ->get();

            if ($statements->isEmpty()) {
                throw new PeriodStateConflict('Periode belum memiliki slip gaji.', 'PERIOD_NOT_READY');
            }

            if ($statements->contains(fn (SalaryStatement $statement): bool => $statement->status !== SalaryStatement::STATUS_REVIEWED)) {
                throw new PeriodStateConflict('Semua slip gaji harus ditinjau sebelum periode disetujui.', 'PERIOD_NOT_READY');
            }

            $period->update([
                'status' => PayrollPeriod::STATUS_APPROVED,
                'approved_by' => $actorUserId,
                'approved_at' => now(),
            ]);

            $this->auditLogger->log(
                'payroll_period',
                (string) $period->id,
                'payroll_period.approved',
                null,
                [
                    'period' => $period->period,
                    'statement_count' => $statements->count(),
                ],
                null,
                $actorUserId,
            );

            return $period->fresh();
        });
    }
}
