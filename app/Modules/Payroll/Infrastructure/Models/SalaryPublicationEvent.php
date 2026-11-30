<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'payroll_period_id',
    'salary_statement_id',
    'action',
    'actor_user_id',
    'statement_count',
    'idempotency_key',
    'recorded_at',
])]
class SalaryPublicationEvent extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
        ];
    }
}
