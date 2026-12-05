<?php

namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\Employee;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use App\Modules\Tasks\Infrastructure\Models\Task;
use App\Modules\Tasks\Infrastructure\Models\TaskAssignment;
use App\Modules\Tasks\Infrastructure\Models\TaskSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class DashboardApprovalQueueTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function asHr(): void
    {
        Sanctum::actingAs($this->makeHrUser());
    }

    /**
     * @return array{0: Employee, 1: User}
     */
    private function assignedEmployee(?int $divisionId = null): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord([
            'user_id' => $user->id,
            'division_id' => $divisionId,
        ]);
        $shift = $this->makeShift(['start_time' => '08:00:00', 'end_time' => '17:00:00']);

        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
        ]);

        return [$employee, $user];
    }

    private function pendingCorrection(int $userId, string $date = '2026-12-04'): ClockRecord
    {
        return ClockRecord::create([
            'user_id' => $userId,
            'date' => $date,
            'clock_in' => CarbonImmutable::parse($date.' 08:00:00', 'Asia/Jakarta')->utc(),
            'status' => 'pending_review',
            'correction_reason' => 'Lupa clock-out',
        ]);
    }

    private function pendingLeave(
        int $employeeId,
        string $type = 'cuti',
        string $status = 'submitted',
        string $approvalStatus = 'pending',
    ): AdministrativeRequest {
        $request = AdministrativeRequest::create([
            'employee_id' => $employeeId,
            'request_type' => $type,
            'category' => $type === 'cuti' ? 'tahunan' : 'sakit',
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-09',
            'day_portion' => 'full',
            'day_count' => 2,
            'reason' => 'Keperluan keluarga.',
            'status' => $status,
            'submitted_at' => now(),
        ]);

        $request->approvals()->create([
            'round' => 1,
            'step_order' => 1,
            'approver_role' => 'hr',
            'status' => $approvalStatus,
        ]);

        return $request;
    }

    private function pendingTask(int $employeeId, string $taskStatus = 'assigned', string $review = 'pending'): TaskSubmission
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

    public function test_returns_all_three_queues_with_names_and_totals(): void
    {
        $division = $this->makeDivision();
        [$employee, $user] = $this->assignedEmployee($division->id);
        $this->pendingCorrection($user->id);
        $this->pendingLeave($employee->id);
        $this->pendingTask($employee->id);
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/approval-queue?division_id='.$division->id)
            ->assertOk()
            ->assertJsonPath('data.totals.attendance_corrections', 1)
            ->assertJsonPath('data.totals.leave_requests', 1)
            ->assertJsonPath('data.totals.task_submissions', 1)
            ->assertJsonPath('data.totals.all', 3)
            ->assertJsonPath('data.attendance_corrections.0.employee_name', $employee->full_name)
            ->assertJsonPath('data.attendance_corrections.0.reason', 'Lupa clock-out')
            ->assertJsonPath('data.leave_requests.0.request_type', 'cuti')
            ->assertJsonPath(
                'data.task_submissions.0.task_title',
                fn (string $title): bool => str_starts_with($title, 'Laporan stok'),
            );
    }

    public function test_excludes_decided_items_and_lembur(): void
    {
        $division = $this->makeDivision();
        [$employee] = $this->assignedEmployee($division->id);
        $this->pendingLeave($employee->id, 'cuti', 'approved');
        $this->pendingLeave($employee->id, 'cuti', 'submitted', 'approved');
        $this->pendingLeave($employee->id, 'lembur');
        $this->pendingTask($employee->id, 'assigned', 'approved');
        $this->pendingTask($employee->id, 'cancelled', 'pending');
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/approval-queue?division_id='.$division->id)
            ->assertOk()
            ->assertJsonPath('data.totals.all', 0)
            ->assertJsonCount(0, 'data.leave_requests')
            ->assertJsonCount(0, 'data.task_submissions');
    }

    public function test_applies_the_division_filter_and_caps_lists_at_20(): void
    {
        $a = $this->makeDivision();
        $b = $this->makeDivision();
        [$employeeA, $userA] = $this->assignedEmployee($a->id);
        [$employeeB, $userB] = $this->assignedEmployee($b->id);

        foreach (range(1, 21) as $day) {
            $this->pendingCorrection($userA->id, '2026-12-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT));
        }
        $this->pendingCorrection($userB->id);
        $this->asHr();

        $this->getJson('/api/v1/hr/dashboard/approval-queue?division_id='.$a->id)
            ->assertOk()
            ->assertJsonPath('data.totals.attendance_corrections', 21)
            ->assertJsonCount(20, 'data.attendance_corrections');

        $this->getJson('/api/v1/hr/dashboard/approval-queue?division_id='.$b->id)
            ->assertOk()
            ->assertJsonPath('data.totals.attendance_corrections', 1)
            ->assertJsonCount(1, 'data.attendance_corrections');
    }

    public function test_employee_role_is_forbidden(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());

        $this->getJson('/api/v1/hr/dashboard/approval-queue')->assertForbidden();
    }
}
