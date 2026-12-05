<?php

namespace Tests\Feature\Leave;

use App\Modules\Leave\Contracts\PendingLeaveDirectory;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class PendingLeaveDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function request(int $employeeId, string $type = 'cuti', string $status = 'submitted'): AdministrativeRequest
    {
        return AdministrativeRequest::create([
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
    }

    private function pendingApproval(AdministrativeRequest $request, string $status = 'pending'): void
    {
        $request->approvals()->create([
            'round' => 1,
            'step_order' => 1,
            'approver_role' => 'hr',
            'status' => $status,
        ]);
    }

    public function test_returns_submitted_cuti_and_izin_with_a_pending_approval(): void
    {
        $a = $this->makeEmployeeRecord();
        $b = $this->makeEmployeeRecord();
        $cuti = $this->request($a->id, 'cuti');
        $izin = $this->request($b->id, 'izin');
        $this->pendingApproval($cuti);
        $this->pendingApproval($izin);

        $rows = app(PendingLeaveDirectory::class)->pendingRequests([$a->id, $b->id]);

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([$cuti->id, $izin->id], array_column($rows, 'id'));
    }

    public function test_excludes_lembur_approved_requests_and_decided_approvals(): void
    {
        $employee = $this->makeEmployeeRecord();
        $lembur = $this->request($employee->id, 'lembur');
        $approved = $this->request($employee->id, 'cuti', 'approved');
        $decided = $this->request($employee->id, 'cuti');
        $this->pendingApproval($lembur);
        $this->pendingApproval($approved);
        $this->pendingApproval($decided, 'approved');

        $this->assertSame([], app(PendingLeaveDirectory::class)->pendingRequests([$employee->id]));
    }

    public function test_filters_by_employee_ids_and_empty_list_returns_empty(): void
    {
        $a = $this->makeEmployeeRecord();
        $b = $this->makeEmployeeRecord();
        foreach ([$a, $b] as $employee) {
            $this->pendingApproval($this->request($employee->id));
        }

        $directory = app(PendingLeaveDirectory::class);

        $this->assertCount(1, $directory->pendingRequests([$a->id]));
        $this->assertSame([], $directory->pendingRequests([]));
    }
}
