<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'payroll_period_id',
    'employee_id',
    'employee_compensation_id',
    'version',
    'supersedes_statement_id',
    'currency',
    'total_earnings',
    'total_deductions',
    'net_salary',
    'status',
    'flags',
    'reviewed_by',
    'reviewed_at',
    'published_at',
])]
class SalaryStatement extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'flags' => 'array',
            'reviewed_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    public function components(): HasMany
    {
        return $this->hasMany(SalaryComponent::class);
    }

    public function recalculateTotals(): void
    {
        $this->total_earnings = round((float) $this->components()->where('kind', SalaryComponent::KIND_EARNING)->sum('amount'), 2);
        $this->total_deductions = round((float) $this->components()->where('kind', SalaryComponent::KIND_DEDUCTION)->sum('amount'), 2);
        $this->net_salary = round((float) $this->total_earnings - (float) $this->total_deductions, 2);
        $this->save();
    }

    public function addFlag(string $flag): void
    {
        $flags = $this->flags ?? [];

        if (! in_array($flag, $flags, true)) {
            $flags[] = $flag;
        }

        $this->flags = $flags;
        $this->save();
    }
}
