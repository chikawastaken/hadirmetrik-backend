<?php

namespace App\Modules\Reports\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class DashboardDate
{
    public static function today(): string
    {
        return CarbonImmutable::now(config('hadirmetrik.reporting.timezone', 'Asia/Jakarta'))
            ->toDateString();
    }

    /**
     * @return array{from: string, to: string}
     */
    public static function range(?string $from, ?string $to): array
    {
        $to ??= $from ?? self::today();
        $from ??= $to;

        if ($from > $to) {
            throw ValidationException::withMessages([
                'from' => 'Tanggal awal harus sebelum tanggal akhir.',
            ]);
        }

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 30) {
            throw ValidationException::withMessages([
                'to' => 'Rentang maksimal 31 hari.',
            ]);
        }

        return ['from' => $from, 'to' => $to];
    }
}
