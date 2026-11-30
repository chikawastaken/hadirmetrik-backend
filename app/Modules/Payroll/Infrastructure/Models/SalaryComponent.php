<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'salary_statement_id',
    'kind',
    'code',
    'label',
    'explanation',
    'quantity',
    'rate',
    'amount',
    'source',
    'source_ref',
    'sort_order',
])]
class SalaryComponent extends Model
{
    public const KIND_EARNING = 'earning';

    public const KIND_DEDUCTION = 'deduction';

    public const SOURCE_COMPENSATION = 'compensation';

    public const SOURCE_ATTENDANCE = 'attendance';

    public const SOURCE_REQUEST = 'request';

    public const SOURCE_MANUAL = 'manual';

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'rate' => 'float',
            'amount' => 'float',
        ];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(SalaryStatement::class, 'salary_statement_id');
    }
}
