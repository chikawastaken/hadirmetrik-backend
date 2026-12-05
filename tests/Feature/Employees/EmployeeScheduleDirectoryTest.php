<?php

namespace Tests\Feature\Employees;

use App\Modules\Employees\Contracts\EmployeeScheduleDirectory;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class EmployeeScheduleDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    public function test_shifts_on_returns_the_latest_assignment_per_employee(): void
    {
        $employee = $this->makeEmployeeRecord();
        $old = $this->makeShift(['name' => 'Pagi', 'start_time' => '08:00:00']);
        $new = $this->makeShift(['name' => 'Siang', 'start_time' => '11:00:00']);

        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $old->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]);
        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $new->id,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
        ]);

        $result = app(EmployeeScheduleDirectory::class)->shiftsOn([$employee->id], '2026-12-05');

        $this->assertCount(1, $result);
        $this->assertSame($new->id, $result[$employee->id]->shiftId);
    }

    public function test_shifts_on_omits_employees_without_an_assignment(): void
    {
        $employee = $this->makeEmployeeRecord();

        $this->assertSame([], app(EmployeeScheduleDirectory::class)->shiftsOn([$employee->id], '2026-12-05'));
    }

    public function test_shifts_on_returns_empty_for_an_empty_list(): void
    {
        $this->assertSame([], app(EmployeeScheduleDirectory::class)->shiftsOn([], '2026-12-05'));
    }
}
