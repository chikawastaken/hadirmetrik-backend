<?php

namespace Tests\Feature\Leave;

use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class ApprovedLeaveDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function request(int $employeeId, string $status, string $start, string $end, string $type = 'cuti'): AdministrativeRequest
    {
        return AdministrativeRequest::create([
            'employee_id' => $employeeId,
            'request_type' => $type,
            'category' => 'tahunan',
            'start_date' => $start,
            'end_date' => $end,
            'day_portion' => 'full',
            'day_count' => 2,
            'reason' => 'Keperluan keluarga.',
            'status' => $status,
            'submitted_at' => now(),
        ]);
    }

    public function test_returns_approved_dates_grouped_by_employee(): void
    {
        $a = $this->makeEmployeeRecord();
        $b = $this->makeEmployeeRecord();
        $this->request($a->id, 'approved', '2026-12-07', '2026-12-08');
        $this->request($b->id, 'approved', '2026-12-09', '2026-12-09');

        $result = app(ApprovedLeaveDirectory::class)
            ->approvedDatesByEmployee([$a->id, $b->id], '2026-12-01', '2026-12-31');

        $this->assertSame(['2026-12-07', '2026-12-08'], $result[$a->id]);
        $this->assertSame(['2026-12-09'], $result[$b->id]);
    }

    public function test_ignores_rejected_and_non_leave_requests(): void
    {
        $employee = $this->makeEmployeeRecord();
        $this->request($employee->id, 'rejected', '2026-12-07', '2026-12-08');
        $this->request($employee->id, 'approved', '2026-12-07', '2026-12-08', 'lembur');

        $result = app(ApprovedLeaveDirectory::class)
            ->approvedDatesByEmployee([$employee->id], '2026-12-01', '2026-12-31');

        $this->assertSame([], $result);
    }

    public function test_clamps_dates_to_the_requested_range(): void
    {
        $employee = $this->makeEmployeeRecord();
        $this->request($employee->id, 'approved', '2026-11-28', '2026-12-02');

        $result = app(ApprovedLeaveDirectory::class)
            ->approvedDatesByEmployee([$employee->id], '2026-12-01', '2026-12-31');

        $this->assertSame(['2026-12-01', '2026-12-02'], $result[$employee->id]);
    }

    public function test_returns_empty_for_an_empty_list(): void
    {
        $this->assertSame([], app(ApprovedLeaveDirectory::class)->approvedDatesByEmployee([], '2026-12-01', '2026-12-31'));
    }
}
