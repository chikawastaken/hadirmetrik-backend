<?php

namespace App\Modules\Reports\Application\Summary;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Reports\Application\DashboardScope\ResolveDashboardScope;
use App\Modules\Reports\Support\DashboardDate;

final class BuildDashboardSummary
{
    public function __construct(
        private readonly ResolveDashboardScope $scope,
        private readonly AttendanceReportDirectory $attendance,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function execute(?int $divisionId, ?string $date): array
    {
        $date ??= DashboardDate::today();
        $scope = $this->scope->execute($divisionId);
        $day = $this->attendance->dailyCounts($scope->ids, $date, $date)[0] ?? [
            'present' => 0,
            'late' => 0,
            'absent' => 0,
            'on_leave' => 0,
            'not_checked_out' => 0,
        ];

        return [
            'date' => $date,
            'division_id' => $divisionId,
            'total_employees' => count($scope->ids),
            'present' => $day['present'],
            'late' => $day['late'],
            'absent' => $day['absent'],
            'on_leave' => $day['on_leave'],
            'not_checked_out' => $day['not_checked_out'],
        ];
    }
}
