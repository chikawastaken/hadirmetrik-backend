<?php

namespace App\Modules\Payroll\Application\PublishPeriod;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Notification\Contracts\NotificationDispatcher;
use App\Modules\Payroll\Application\Exceptions\PeriodNotFound;
use App\Modules\Payroll\Application\Exceptions\PeriodStateConflict;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryPublicationEvent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;

final class PublishPayrollPeriod
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly EmployeeDirectory $employees,
        private readonly NotificationDispatcher $notifications,
    ) {}

    /**
     * @return array{period:PayrollPeriod, statement_count:int, notifications_queued:int, replayed:bool}
     */
    public function execute(int $periodId, int $actorUserId, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($periodId, $actorUserId, $idempotencyKey): array {
            $period = PayrollPeriod::query()->find($periodId);

            if ($period === null) {
                throw new PeriodNotFound;
            }

            $existing = SalaryPublicationEvent::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                if ((int) $existing->payroll_period_id !== (int) $period->id) {
                    throw new PeriodStateConflict('Idempotency-Key sudah dipakai untuk periode lain.');
                }

                return [
                    'period' => $period->fresh(),
                    'statement_count' => (int) $existing->statement_count,
                    'notifications_queued' => 0,
                    'replayed' => true,
                ];
            }

            if ($period->status === PayrollPeriod::STATUS_PUBLISHED) {
                throw new PeriodStateConflict('Periode ini sudah dipublikasikan.');
            }

            if ($period->status !== PayrollPeriod::STATUS_APPROVED) {
                throw new PeriodStateConflict('Periode harus disetujui sebelum dipublikasikan.', 'PERIOD_NOT_READY');
            }

            $statements = $period->statements()
                ->whereNotIn('status', [SalaryStatement::STATUS_SUPERSEDED, SalaryStatement::STATUS_CANCELLED])
                ->get();

            if ($statements->isEmpty()) {
                throw new PeriodStateConflict('Periode belum memiliki slip gaji.', 'PERIOD_NOT_READY');
            }

            if ($statements->contains(fn (SalaryStatement $statement): bool => $statement->status !== SalaryStatement::STATUS_REVIEWED)) {
                throw new PeriodStateConflict('Semua slip gaji harus ditinjau sebelum dipublikasikan.', 'PERIOD_NOT_READY');
            }

            $now = now();

            foreach ($statements as $statement) {
                $statement->update([
                    'status' => SalaryStatement::STATUS_PUBLISHED,
                    'published_at' => $now,
                ]);
            }

            $period->update([
                'status' => PayrollPeriod::STATUS_PUBLISHED,
                'published_by' => $actorUserId,
                'published_at' => $now,
            ]);

            SalaryPublicationEvent::query()->create([
                'payroll_period_id' => $period->id,
                'salary_statement_id' => null,
                'action' => 'period.published',
                'actor_user_id' => $actorUserId,
                'statement_count' => $statements->count(),
                'idempotency_key' => $idempotencyKey,
                'recorded_at' => $now,
            ]);

            $notificationsQueued = 0;

            foreach ($statements as $statement) {
                $employee = $this->employees->findById($statement->employee_id);

                if ($employee?->userId === null) {
                    continue;
                }

                $this->notifications->send(
                    $employee->userId,
                    'gaji',
                    'Slip gaji terbit',
                    'Slip gaji periode '.$period->period.' sudah tersedia.',
                    ['type' => 'salary', 'id' => $statement->id],
                );

                $notificationsQueued++;
            }

            $this->auditLogger->log(
                'payroll_period',
                (string) $period->id,
                'salary.published',
                null,
                [
                    'period' => $period->period,
                    'statement_count' => $statements->count(),
                    'notifications_queued' => $notificationsQueued,
                ],
                null,
                $actorUserId,
            );

            return [
                'period' => $period->fresh(),
                'statement_count' => $statements->count(),
                'notifications_queued' => $notificationsQueued,
                'replayed' => false,
            ];
        });
    }
}
