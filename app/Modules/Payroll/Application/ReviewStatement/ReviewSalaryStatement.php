<?php

namespace App\Modules\Payroll\Application\ReviewStatement;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Application\Exceptions\StatementStateConflict;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;

final class ReviewSalaryStatement
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(int $statementId, int $actorUserId): SalaryStatement
    {
        $statement = SalaryStatement::query()->find($statementId);

        if ($statement === null) {
            throw new StatementNotFound;
        }

        if ($statement->status !== SalaryStatement::STATUS_DRAFT) {
            throw new StatementStateConflict('Hanya slip draft yang dapat ditinjau.');
        }

        $statement->update([
            'status' => SalaryStatement::STATUS_REVIEWED,
            'reviewed_by' => $actorUserId,
            'reviewed_at' => now(),
        ]);

        $this->auditLogger->log(
            'salary_statement',
            (string) $statement->id,
            'salary.reviewed',
            null,
            [
                'status' => $statement->status,
                'total_earnings' => (float) $statement->total_earnings,
                'total_deductions' => (float) $statement->total_deductions,
                'net_salary' => (float) $statement->net_salary,
            ],
            null,
            $actorUserId,
        );

        return $statement->fresh(['period', 'components']);
    }
}
