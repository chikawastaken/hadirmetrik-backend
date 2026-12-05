<?php

namespace App\Modules\Reports\Application\ApprovalQueue;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Leave\Contracts\PendingLeaveDirectory;
use App\Modules\Reports\Application\DashboardScope\ResolveDashboardScope;
use App\Modules\Tasks\Contracts\PendingTaskReviewDirectory;

final class BuildApprovalQueue
{
    private const LIMIT = 20;

    public function __construct(
        private readonly ResolveDashboardScope $scope,
        private readonly AttendanceReportDirectory $attendance,
        private readonly PendingLeaveDirectory $leave,
        private readonly PendingTaskReviewDirectory $tasks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(?int $divisionId): array
    {
        $scope = $this->scope->execute($divisionId);

        $corrections = [];
        foreach ($this->attendance->pendingCorrections($scope->ids) as $row) {
            $employee = $scope->employees[$row['employee_id']] ?? null;

            if ($employee === null) {
                continue;
            }

            $corrections[] = [
                'id' => $row['id'],
                'employee_id' => $row['employee_id'],
                'employee_name' => $employee->name,
                'date' => $row['date'],
                'clock_in' => $row['clock_in'],
                'reason' => $row['correction_reason'],
            ];
        }

        $leaves = [];
        foreach ($this->leave->pendingRequests($scope->ids) as $row) {
            $employee = $scope->employees[$row['employee_id']] ?? null;

            if ($employee === null) {
                continue;
            }

            $leaves[] = [
                'id' => $row['id'],
                'employee_id' => $row['employee_id'],
                'employee_name' => $employee->name,
                'request_type' => $row['request_type'],
                'category' => $row['category'],
                'start_date' => $row['start_date'],
                'end_date' => $row['end_date'],
                'submitted_at' => $row['submitted_at'],
            ];
        }

        $taskSubmissions = [];
        foreach ($this->tasks->pendingSubmissions($scope->ids) as $row) {
            $employee = $scope->employees[$row['employee_id']] ?? null;

            if ($employee === null) {
                continue;
            }

            $taskSubmissions[] = [
                'id' => $row['id'],
                'employee_id' => $row['employee_id'],
                'employee_name' => $employee->name,
                'task_id' => $row['task_id'],
                'task_title' => $row['task_title'],
                'submitted_at' => $row['submitted_at'],
            ];
        }

        return [
            'division_id' => $divisionId,
            'totals' => [
                'attendance_corrections' => count($corrections),
                'leave_requests' => count($leaves),
                'task_submissions' => count($taskSubmissions),
                'all' => count($corrections) + count($leaves) + count($taskSubmissions),
            ],
            'attendance_corrections' => array_slice($corrections, 0, self::LIMIT),
            'leave_requests' => array_slice($leaves, 0, self::LIMIT),
            'task_submissions' => array_slice($taskSubmissions, 0, self::LIMIT),
        ];
    }
}
