<?php

namespace App\Modules\Reports\Support;

use Carbon\CarbonImmutable;

final class DashboardDate
{
    public static function today(): string
    {
        return CarbonImmutable::now(config('hadirmetrik.reporting.timezone', 'Asia/Jakarta'))
            ->toDateString();
    }
}
