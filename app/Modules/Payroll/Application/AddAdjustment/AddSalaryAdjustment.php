<?php

namespace App\Modules\Payroll\Application\AddAdjustment;

use App\Modules\Audit\Contracts\AuditLogger;
use App\Modules\Payroll\Application\Exceptions\StatementNotFound;
use App\Modules\Payroll\Application\Exceptions\StatementStateConflict;
use App\Modules\Payroll\Infrastructure\Models\SalaryComponent;
use App\Modules\Payroll\Infrastructure\Models\SalaryStatement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AddSalaryAdjustment
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @param  array{kind:string, label:string, amount:numeric, explanation:string}  $input
     */
    public function execute(int $statementId, array $input, int $actorUserId): SalaryStatement
    {
        return DB::transaction(function () use ($statementId, $input, $actorUserId): SalaryStatement {
            $statement = SalaryStatement::query()->find($statementId);

            if ($statement === null) {
                throw new StatementNotFound;
            }

            if ($statement->status !== SalaryStatement::STATUS_DRAFT) {
                throw new StatementStateConflict('Penyesuaian hanya dapat dilakukan pada slip draft.');
            }

            $kind = (string) $input['kind'];
            $amount = round((float) $input['amount'], 2);

            $earnings = (float) $statement->total_earnings + ($kind === SalaryComponent::KIND_EARNING ? $amount : 0);
            $deductions = (float) $statement->total_deductions + ($kind === SalaryComponent::KIND_DEDUCTION ? $amount : 0);

            if ($deductions > $earnings) {
                throw ValidationException::withMessages([
                    'amount' => ['Total potongan melebihi pendapatan slip.'],
                ]);
            }

            $sortOrder = (int) $statement->components()->max('sort_order') + 1;

            SalaryComponent::query()->create([
                'salary_statement_id' => $statement->id,
                'kind' => $kind,
                'code' => 'manual_adjustment',
                'label' => (string) $input['label'],
                'explanation' => (string) $input['explanation'],
                'amount' => $amount,
                'source' => SalaryComponent::SOURCE_MANUAL,
                'sort_order' => $sortOrder,
            ]);

            $statement->recalculateTotals();
            $statement->addFlag('manual_adjustment');

            $this->auditLogger->log(
                'salary_statement',
                (string) $statement->id,
                'salary.adjusted',
                null,
                [
                    'kind' => $kind,
                    'label' => (string) $input['label'],
                    'amount' => $amount,
                    'net_salary' => (float) $statement->net_salary,
                ],
                null,
                $actorUserId,
            );

            return $statement->fresh(['period', 'components']);
        });
    }
}
