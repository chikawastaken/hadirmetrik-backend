<?php

namespace App\Modules\Reports\Application\Trend;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Reports\Application\DashboardScope\ResolveDashboardScope;
use App\Modules\Reports\Support\DashboardDate;
use Carbon\CarbonImmutable;

final class BuildAttendanceTrend
{
    public function __construct(
        private readonly ResolveDashboardScope $scope,
        private readonly AttendanceReportDirectory $attendance,
    ) {}

    /**
     * @return array{
     *     from: string,
     *     to: string,
     *     division_id: ?int,
     *     days: list<array<string, int|string>>
     * }
     */
    public function execute(?int $divisionId, ?string $from, ?string $to): array
    {
        ['from' => $fromDate, 'to' => $toDate] = DashboardDate::range($from, $to);
        $scope = $this->scope->execute($divisionId);

        $days = $scope->ids === []
            ? $this->zeroDays($fromDate, $toDate)
            : $this->attendance->dailyCounts($scope->ids, $fromDate, $toDate);

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'division_id' => $divisionId,
            'days' => $days,
        ];
    }

    /**
     * @return list<array<string, int|string>>
     */
    private function zeroDays(string $from, string $to): array
    {
        $days = [];
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        while ($cursor->lessThanOrEqualTo($end)) {
            $days[] = [
                'date' => $cursor->toDateString(),
                'present' => 0,
                'late' => 0,
                'absent' => 0,
                'on_leave' => 0,
                'not_checked_out' => 0,
            ];

            $cursor = $cursor->addDay();
        }

        return $days;
    }
}
