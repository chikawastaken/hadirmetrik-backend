<?php

namespace App\Modules\Payroll\Application\PublishStatement;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Employees\Contracts\EmployeeDirectory;
use App\Modules\Notification\Contracts\NotificationDispatcher;
use App\Modules\Payroll\Application\Exceptions\PeriodStateConflict;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Application\Exceptions\StatementStateConflict;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\SalaryPublicationEvent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;

final class PublishSalaryStatement
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly EmployeeDirectory $employees,
        private readonly NotificationDispatcher $notifications,
    ) {}

    public function execute(int $statementId, int $actorUserId): SalaryStatement
    {
        return DB::transaction(function () use ($statementId, $actorUserId): SalaryStatement {
            $statement = SalaryStatement::query()->find($statementId);

            if ($statement === null) {
                throw new StatementNotFound;
            }

            if ($statement->status !== SalaryStatement::STATUS_REVIEWED) {
                throw new StatementStateConflict('Hanya slip yang sudah ditinjau yang dapat dipublikasikan.');
            }

            $period = $statement->period()->first();

            if ($period?->status !== PayrollPeriod::STATUS_PUBLISHED) {
                throw new PeriodStateConflict('Periode belum dipublikasikan.', 'PERIOD_NOT_READY');
            }

            $now = now();

            $statement->update([
                'status' => SalaryStatement::STATUS_PUBLISHED,
                'published_at' => $now,
            ]);

            SalaryPublicationEvent::query()->create([
                'payroll_period_id' => $statement->payroll_period_id,
                'salary_statement_id' => $statement->id,
                'action' => 'statement.published',
                'actor_user_id' => $actorUserId,
                'recorded_at' => $now,
            ]);

            $employee = $this->employees->findById($statement->employee_id);

            if ($employee?->userId !== null) {
                $this->notifications->send(
                    $employee->userId,
                    'gaji',
                    'Slip gaji diperbarui',
                    'Slip gaji periode '.$period->period.' versi '.$statement->version.' sudah tersedia.',
                    ['type' => 'salary', 'id' => $statement->id],
                );
            }

            $this->auditLogger->log(
                'salary_statement',
                (string) $statement->id,
                'salary.published',
                null,
                [
                    'status' => $statement->status,
                    'version' => $statement->version,
                    'total_earnings' => (float) $statement->total_earnings,
                    'total_deductions' => (float) $statement->total_deductions,
                    'net_salary' => (float) $statement->net_salary,
                ],
                null,
                $actorUserId,
            );

            return $statement->fresh(['period', 'components']);
        });
    }
}
