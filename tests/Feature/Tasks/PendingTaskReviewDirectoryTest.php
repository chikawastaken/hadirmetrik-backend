<?php

namespace Tests\Feature\Tasks;

use App\Modules\Tasks\Contracts\PendingTaskReviewDirectory;
use App\Modules\Tasks\Infrastructure\Models\Task;
use App\Modules\Tasks\Infrastructure\Models\TaskAssignment;
use App\Modules\Tasks\Infrastructure\Models\TaskSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PendingTaskReviewDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function submission(int $employeeId, string $taskStatus = 'assigned', string $review = 'pending'): TaskSubmission
    {
        $task = Task::create([
            'created_by' => $this->makeHrUser()->id,
            'title' => 'Laporan stok '.uniqid(),
            'priority' => 'medium',
            'status' => $taskStatus,
            'requires_photo_proof' => false,
            'checklist_template' => [],
        ]);
        $assignment = TaskAssignment::create([
            'task_id' => $task->id,
            'employee_id' => $employeeId,
            'status' => 'submitted',
            'progress_percent' => 100,
            'assigned_at' => now(),
        ]);

        return TaskSubmission::create([
            'task_assignment_id' => $assignment->id,
            'checklist' => [],
            'review_status' => $review,
            'submitted_at' => now(),
        ]);
    }

    public function test_returns_pending_submissions_with_task_title(): void
    {
        $employee = $this->makeEmployeeRecord();
        $submission = $this->submission($employee->id);

        $rows = app(PendingTaskReviewDirectory::class)->pendingSubmissions([$employee->id]);

        $this->assertCount(1, $rows);
        $this->assertSame($submission->id, $rows[0]['id']);
        $this->assertSame($employee->id, $rows[0]['employee_id']);
        $this->assertNotSame('', $rows[0]['task_title']);
    }

    public function test_excludes_reviewed_submissions_and_cancelled_tasks(): void
    {
        $employee = $this->makeEmployeeRecord();
        $this->submission($employee->id, 'assigned', 'approved');
        $this->submission($employee->id, 'cancelled', 'pending');

        $this->assertSame([], app(PendingTaskReviewDirectory::class)->pendingSubmissions([$employee->id]));
    }

    public function test_filters_by_employee_ids_and_empty_list_returns_empty(): void
    {
        $a = $this->makeEmployeeRecord();
        $b = $this->makeEmployeeRecord();
        $this->submission($a->id);
        $this->submission($b->id);

        $directory = app(PendingTaskReviewDirectory::class);

        $this->assertCount(1, $directory->pendingSubmissions([$a->id]));
        $this->assertSame([], $directory->pendingSubmissions([]));
    }
}
