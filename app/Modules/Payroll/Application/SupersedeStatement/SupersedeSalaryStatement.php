<?php

namespace App\Modules\Payroll\Application\SupersedeStatement;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Application\Exceptions\StatementStateConflict;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryPublicationEvent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;

final class SupersedeSalaryStatement
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function execute(int $statementId, int $actorUserId): SalaryStatement
    {
        return DB::transaction(function () use ($statementId, $actorUserId): SalaryStatement {
            $statement = SalaryStatement::query()->find($statementId);

            if ($statement === null) {
                throw new StatementNotFound;
            }

            if ($statement->status !== SalaryStatement::STATUS_PUBLISHED) {
                throw new StatementStateConflict('Hanya slip yang sudah dipublikasikan yang dapat digantikan.');
            }

            $alreadyReplaced = SalaryStatement::query()
                ->where('supersedes_statement_id', $statement->id)
                ->exists();

            if ($alreadyReplaced) {
                throw new StatementStateConflict('Slip ini sudah memiliki versi pengganti.');
            }

            $statement->update(['status' => SalaryStatement::STATUS_SUPERSEDED]);

            $replacement = SalaryStatement::create([
                'payroll_period_id' => $statement->payroll_period_id,
                'employee_id' => $statement->employee_id,
                'employee_compensation_id' => $statement->employee_compensation_id,
                'version' => (int) $statement->version + 1,
                'supersedes_statement_id' => $statement->id,
                'currency' => $statement->currency,
                'total_earnings' => $statement->total_earnings,
                'total_deductions' => $statement->total_deductions,
                'net_salary' => $statement->net_salary,
                'status' => SalaryStatement::STATUS_DRAFT,
                'flags' => $statement->flags ?? [],
            ]);

            foreach ($statement->components()->orderBy('sort_order')->get() as $component) {
                SalaryComponent::create([
                    'salary_statement_id' => $replacement->id,
                    'kind' => $component->kind,
                    'code' => $component->code,
                    'label' => $component->label,
                    'explanation' => $component->explanation,
                    'quantity' => $component->quantity,
                    'rate' => $component->rate,
                    'amount' => $component->amount,
                    'source' => $component->source,
                    'source_ref' => $component->source_ref,
                    'sort_order' => $component->sort_order,
                ]);
            }

            $replacement->recalculateTotals();

            SalaryPublicationEvent::query()->create([
                'payroll_period_id' => $statement->payroll_period_id,
                'salary_statement_id' => $statement->id,
                'action' => 'statement.superseded',
                'actor_user_id' => $actorUserId,
                'recorded_at' => now(),
            ]);

            $this->auditLogger->log(
                'salary_statement',
                (string) $statement->id,
                'salary.superseded',
                ['status' => SalaryStatement::STATUS_PUBLISHED],
                [
                    'status' => SalaryStatement::STATUS_SUPERSEDED,
                    'replacement_id' => $replacement->id,
                    'version' => $replacement->version,
                ],
                null,
                $actorUserId,
            );

            return $replacement->fresh(['period', 'components']);
        });
    }
}
