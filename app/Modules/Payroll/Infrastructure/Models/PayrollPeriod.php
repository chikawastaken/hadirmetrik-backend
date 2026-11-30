<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'period',
    'starts_on',
    'ends_on',
    'pay_date',
    'status',
    'approved_by',
    'approved_at',
    'published_by',
    'published_at',
])]
class PayrollPeriod extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PUBLISHED = 'published';

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'pay_date' => 'date',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function statements(): HasMany
    {
        return $this->hasMany(SalaryStatement::class);
    }

    /**
     * Pay date defaults to the configured day of the period month, clamped to
     * the last day of short months (for example 2026-02).
     */
    public static function defaultPayDate(string $period): string
    {
        $day = max(1, (int) config('hadirmetrik.payroll.pay_date_day', 25));
        $first = CarbonImmutable::createFromFormat('Y-m-d', $period.'-01');

        return $first->startOfMonth()->addDays(min($day, $first->daysInMonth) - 1)->toDateString();
    }
}
