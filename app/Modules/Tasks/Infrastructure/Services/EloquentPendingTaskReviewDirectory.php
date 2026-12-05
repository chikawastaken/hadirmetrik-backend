<?php

namespace App\Modules\Tasks\Infrastructure\Services;

use App\Modules\Tasks\Contracts\PendingTaskReviewDirectory;
use App\Modules\Tasks\Infrastructure\Models\Task;
use App\Modules\Tasks\Infrastructure\Models\TaskAssignment;
use App\Modules\Tasks\Infrastructure\Models\TaskSubmission;

final class EloquentPendingTaskReviewDirectory implements PendingTaskReviewDirectory
{
    public function pendingSubmissions(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $rows = [];

        $submissions = TaskSubmission::query()
            ->with('assignment.task')
            ->where('review_status', TaskSubmission::REVIEW_PENDING)
            ->whereHas('assignment', fn ($query) => $query
                ->whereIn('employee_id', $employeeIds)
                ->where('status', '!=', TaskAssignment::STATUS_CANCELLED))
            ->whereHas('assignment.task', fn ($query) => $query
                ->where('status', '!=', Task::STATUS_CANCELLED))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get();

        foreach ($submissions as $submission) {
            $assignment = $submission->assignment;
            $task = $assignment?->task;

            if ($assignment === null || $task === null) {
                continue;
            }

            $rows[] = [
                'id' => $submission->id,
                'employee_id' => $assignment->employee_id,
                'task_id' => $task->id,
                'task_title' => $task->title,
                'submitted_at' => $submission->submitted_at?->toIso8601String(),
            ];
        }

        return $rows;
    }
}
