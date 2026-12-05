# Phase 8 HR Dashboard Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add real HR dashboard data — daily attendance summary, attendance trend, and approval queue — through a read-only `Reports` module, then wire the existing Flutter `HrDashboard` layout to those endpoints.

**Architecture:** A new `Reports` module composes published contracts from `Employees`, `Attendance`, `Leave`, and `Tasks`. `Attendance` gains a report contract that resolves clock records, shifts, and approved leave in bulk. `Leave` and `Tasks` gain pending-queue contracts. The Flutter screen keeps its existing widgets (`PageHeader`, `Segmented`, `Pill`, `AppCard`, `Bars`, `Loading`) and replaces mock numbers with typed API models.

**Tech Stack:** Laravel 13, PHP 8.4, PHPUnit 12, PostgreSQL/SQLite. Flutter 3, `http`, `flutter_test`.

**Spec:** `docs/superpowers/specs/2026-12-05-phase-8-hr-dashboard-design.md`

**Repos:** backend `/Users/mac/Dev/hadirmetrik-backend`; Flutter `/Users/mac/Dev/HadirMetrik`. Backend branch `feature/phase-8-hr-dashboard` (stacked on `feature/payroll-absence-deduction`). Flutter branch `feature/hr-dashboard-api` from `main`. Each repo gets its own commit/PR.

## Global Constraints

- Routes: `GET /api/v1/hr/dashboard/summary`, `/attendance-trend`, `/approval-queue`; middleware `auth:sanctum`, `password.changed`, `hr.role`; `ApiResponse` envelope.
- `pending_sync`, `synced`, and `pending_review` records with `clock_in` count as present. Only `rejected` is excluded.
- Late = present and `clock_in > shift start + config('hadirmetrik.payroll.late_grace_minutes', 5)`.
- Absent = Mon–Fri working day from `config('hadirmetrik.payroll.working_days')`, past `employment_start`, has a shift assignment, no clock-in, no approved cuti/izin.
- On leave = working day with approved cuti/izin and no clock-in.
- Not checked out = present and no `clock_out` record on that day.
- `late` and `not_checked_out` are subsets of `present`; do not add them to a grand total.
- Trend includes every calendar day in the range, at most 31 days inclusive; weekends are included with `absent = 0`.
- Approval queue: only active, division-scoped employees; cuti/izin only (no `lembur`); lists capped at 20, totals count everything.
- Module boundary: cross-module imports only through `App\Modules\<Module>\Contracts\...`.
- No database migration. No whole-repo Pint. Format only touched PHP files.
- Reporting timezone: `config('hadirmetrik.reporting.timezone', 'Asia/Jakarta')`; explicit `date`/`from`/`to` always wins.
- Flutter: keep the current dashboard visual language; remove cards that have no backend source instead of leaving fake data.

## Review Focus

1. **Grace boundary:** check-in exactly at `08:05:00` is not late; `08:05:01` is late.
2. **Duplicate clock records:** two rows for the same user/date count once, use the earliest non-rejected clock-in, and are not marked "not checked out" when any row has a clock-out.
3. **No shift:** an employee without a shift assignment is never late and never absent.
4. **Weekend:** a Saturday/Sunday clock-in counts as present, but the day is never absent or on-leave.
5. **All-zero trend in Flutter:** an empty or all-zero `late` series must render an empty state, never `Bars` with a zero maximum.

---

### Task 1: Bulk shift lookup in `Employees`

**Files:**
- Modify: `app/Modules/Employees/Contracts/EmployeeScheduleDirectory.php`
- Modify: `app/Modules/Employees/Infrastructure/Services/EloquentEmployeeScheduleDirectory.php`
- Test: `tests/Feature/Employees/EmployeeScheduleDirectoryTest.php`

**Interfaces:**
- Produces: `EmployeeScheduleDirectory::shiftsOn(array $employeeIds, string $date): array<int, ScheduledShift>` — employee id => shift; missing key means no shift that day.

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=EmployeeScheduleDirectoryTest`  
Expected: FAIL because `shiftsOn()` is not defined.

- [ ] **Step 3: Add `shiftsOn()` to the contract**

Add the method and docblock from the spec to `EmployeeScheduleDirectory`. Keep `shiftOn()` unchanged.

- [ ] **Step 4: Implement `shiftsOn()` in `EloquentEmployeeScheduleDirectory`**

One query: `EmployeeShiftAssignment` with `shift`, `whereIn('employee_id', $employeeIds)`, `effective_from <= $date`, `effective_to` null or `>= $date`, `orderByDesc('effective_from')`. Return an array keyed by `employee_id`, keeping the first row per employee (latest wins); skip rows whose `shift` is null. Return `[]` immediately for an empty list.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test --filter=EmployeeScheduleDirectoryTest`  
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Employees/Contracts/EmployeeScheduleDirectory.php \
  app/Modules/Employees/Infrastructure/Services/EloquentEmployeeScheduleDirectory.php \
  tests/Feature/Employees/EmployeeScheduleDirectoryTest.php
git commit -m "feat(employees): add bulk shift lookup for reports"
```

---

### Task 2: Bulk approved-leave dates in `Leave`

**Files:**
- Modify: `app/Modules/Leave/Contracts/ApprovedLeaveDirectory.php`
- Modify: `app/Modules/Leave/Infrastructure/Services/EloquentApprovedLeaveDirectory.php`
- Test: `tests/Feature/Leave/ApprovedLeaveDirectoryTest.php`

**Interfaces:**
- Produces: `ApprovedLeaveDirectory::approvedDatesByEmployee(array $employeeIds, string $from, string $to): array<int, list<string>>` — employee id => ISO dates; missing key means none.

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=ApprovedLeaveDirectoryTest`  
Expected: FAIL because `approvedDatesByEmployee()` is not defined.

- [ ] **Step 3: Add the bulk method to the contract**

Add the signature and docblock from the spec. Keep `approvedDatesFor()` unchanged.

- [ ] **Step 4: Implement the bulk method**

One query on `AdministrativeRequest`: `whereIn('employee_id', $employeeIds)`, `request_type IN ('cuti','izin')`, `status = 'approved'`, date overlap with `[$from, $to]`. Group by `employee_id` and expand each request's clamped date range into a set, exactly like `approvedDatesFor()`. Return only employees with at least one date; `[]` for an empty input.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test --filter=ApprovedLeaveDirectoryTest`  
Expected: PASS (4 tests). Also run the existing payroll tests to prove `approvedDatesFor()` still works: `php artisan test --filter=PayrollAbsenceDeductionTest`.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Leave/Contracts/ApprovedLeaveDirectory.php \
  app/Modules/Leave/Infrastructure/Services/EloquentApprovedLeaveDirectory.php \
  tests/Feature/Leave/ApprovedLeaveDirectoryTest.php
git commit -m "feat(leave): add bulk approved-leave date lookup"
```

---

### Task 3: Pending cuti/izin directory

**Files:**
- Create: `app/Modules/Leave/Contracts/PendingLeaveDirectory.php`
- Create: `app/Modules/Leave/Infrastructure/Services/EloquentPendingLeaveDirectory.php`
- Modify: `app/Modules/Leave/LeaveServiceProvider.php`
- Test: `tests/Feature/Leave/PendingLeaveDirectoryTest.php`

**Interfaces:**
- Consumes: `AdministrativeRequest`, `RequestApproval`.
- Produces: `PendingLeaveDirectory::pendingRequests(array $employeeIds): array` with keys `id`, `employee_id`, `request_type`, `category`, `start_date`, `end_date`, `submitted_at`.

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=PendingLeaveDirectoryTest`  
Expected: FAIL because the contract/implementation do not exist.

- [ ] **Step 3: Create the contract and implementation**

Contract: `pendingRequests(array $employeeIds): array` with the docblock from the spec.

Implementation: return `[]` for an empty list. Query `AdministrativeRequest` with `whereIn('employee_id', $employeeIds)`, `whereIn('request_type', ['cuti','izin'])`, `whereIn('status', ['submitted','under_review'])`, and `whereHas('approvals', fn ($q) => $q->where('status', 'pending'))`. Order by `submitted_at` desc, `id` desc. Map `start_date`/`end_date` with `->toDateString()` and `submitted_at` with `?->toIso8601String()`.

- [ ] **Step 4: Bind the contract**

Add `$this->app->bind(PendingLeaveDirectory::class, EloquentPendingLeaveDirectory::class);` to `LeaveServiceProvider::register()`.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test --filter=PendingLeaveDirectoryTest`  
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Leave/Contracts/PendingLeaveDirectory.php \
  app/Modules/Leave/Infrastructure/Services/EloquentPendingLeaveDirectory.php \
  app/Modules/Leave/LeaveServiceProvider.php \
  tests/Feature/Leave/PendingLeaveDirectoryTest.php
git commit -m "feat(leave): add pending cuti/izin queue directory"
```

---

### Task 4: Pending task-review directory

**Files:**
- Create: `app/Modules/Tasks/Contracts/PendingTaskReviewDirectory.php`
- Create: `app/Modules/Tasks/Infrastructure/Services/EloquentPendingTaskReviewDirectory.php`
- Modify: `app/Modules/Tasks/TasksServiceProvider.php`
- Test: `tests/Feature/Tasks/PendingTaskReviewDirectoryTest.php`

**Interfaces:**
- Consumes: `Task`, `TaskAssignment`, `TaskSubmission`.
- Produces: `PendingTaskReviewDirectory::pendingSubmissions(array $employeeIds): array` with keys `id`, `employee_id`, `task_id`, `task_title`, `submitted_at`.

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=PendingTaskReviewDirectoryTest`  
Expected: FAIL because the contract/implementation do not exist.

- [ ] **Step 3: Create the contract and implementation**

Contract: `pendingSubmissions(array $employeeIds): array` with the spec docblock.

Implementation: return `[]` for an empty list. Query `TaskSubmission` with `review_status = 'pending'`, `whereHas('assignment', ...)` filtering `whereIn('employee_id', $employeeIds)` and `status != 'cancelled'`, and `whereHas('assignment.task', fn ($q) => $q->where('status', '!=', 'cancelled'))`. Eager-load `assignment.task`. Order by `submitted_at` desc, `id` desc. Map `task_id` and `task_title` from the loaded relation.

- [ ] **Step 4: Bind the contract**

Add `$this->app->bind(PendingTaskReviewDirectory::class, EloquentPendingTaskReviewDirectory::class);` to `TasksServiceProvider::register()`.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test --filter=PendingTaskReviewDirectoryTest`  
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Tasks/Contracts/PendingTaskReviewDirectory.php \
  app/Modules/Tasks/Infrastructure/Services/EloquentPendingTaskReviewDirectory.php \
  app/Modules/Tasks/TasksServiceProvider.php \
  tests/Feature/Tasks/PendingTaskReviewDirectoryTest.php
git commit -m "feat(tasks): add pending task review directory"
```

---

### Task 5: Attendance report directory (counts + corrections)

**Files:**
- Create: `app/Modules/Attendance/Contracts/AttendanceReportDirectory.php`
- Create: `app/Modules/Attendance/Infrastructure/Services/EloquentAttendanceReportDirectory.php`
- Modify: `app/Modules/Attendance/AttendanceServiceProvider.php`
- Test: `tests/Feature/Attendance/AttendanceReportDirectoryTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory::findActiveByIds()`, `EmployeeScheduleDirectory::shiftsOn()`, `ApprovedLeaveDirectory::approvedDatesByEmployee()`, `ClockRecord`.
- Produces: `AttendanceReportDirectory::dailyCounts(array $employeeIds, string $from, string $to): array` and `pendingCorrections(array $employeeIds): array`.

- [ ] **Step 1: Write the failing test**

Use a fixed weekday range `2026-12-07` (Monday) to `2026-12-09` (Wednesday) and a shift `08:00:00` / `Asia/Jakarta`. Create clock-in values with `CarbonImmutable::parse($date.' '.$time, 'Asia/Jakarta')->utc()`.

```php
namespace Tests\Feature\Attendance;

use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class AttendanceReportDirectoryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    private function assignedEmployee(array $attributes = []): array
    {
        $user = $this->makeEmployeeUser();
        $employee = $this->makeEmployeeRecord(array_merge(['user_id' => $user->id], $attributes));
        $shift = $this->makeShift(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id,
            'shift_id' => $shift->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
        ]);

        return [$employee, $user];
    }

    private function clock(int $userId, string $date, string $time, ?string $out = null, string $status = 'synced'): ClockRecord
    {
        return ClockRecord::create([
            'user_id' => $userId,
            'date' => $date,
            'clock_in' => CarbonImmutable::parse($date.' '.$time, 'Asia/Jakarta')->utc(),
            'clock_out' => $out === null ? null : CarbonImmutable::parse($date.' '.$out, 'Asia/Jakarta')->utc(),
            'status' => $status,
        ]);
    }

    public function test_daily_counts_cover_present_late_absent_on_leave_and_not_checked_out(): void
    {
        // 2026-12-07: one on-time check-in with clock-out, one late check-in without clock-out,
        // one absent employee, one approved-leave employee.
        // 2026-12-08: one pending_sync check-in.
        // Assertions: present 2, late 1, absent 1, on_leave 1, not_checked_out 1 on 12-07;
        // present 1 on 12-08; all zero on 12-09.
    }

    public function test_pending_sync_counts_as_present(): void
    {
        // clock-in status pending_sync on 2026-12-07 => present 1.
    }

    public function test_grace_boundary_is_not_late_but_one_second_after_is(): void
    {
        // 08:05:00 => present 1, late 0; a second employee at 08:05:01 => late 1.
    }

    public function test_duplicate_records_count_once_and_use_the_earliest_clock_in(): void
    {
        // Two rows: 08:01 and 08:10 on the same date => present 1; late 0.
        // Add clock_out on the later row => not_checked_out 0.
    }

    public function test_weekend_clock_in_is_present_but_never_absent(): void
    {
        // Saturday 2026-12-05 with a clock-in => present 1, absent 0.
        // Another scheduled employee without a clock-in on Saturday => absent 0.
    }

    public function test_employee_without_shift_is_neither_late_nor_absent(): void
    {
        // Employee with a 09:00 clock-in and no assignment => present 1, late 0, absent 0.
    }

    public function test_clock_in_wins_over_approved_leave(): void
    {
        // Approved cuti 12-07..12-08 plus a clock-in on 12-07 => present 1, on_leave 1 (12-08).
    }

    public function test_rejected_clock_record_is_not_present(): void
    {
        // status rejected => present 0, absent 1.
    }

    public function test_pending_corrections_maps_user_to_employee_and_skips_unknown_users(): void
    {
        // clock status pending_review for a known employee + a clock for a user without an employee.
        // Assert one row with employee_id and correction_reason.
    }

    public function test_empty_employee_list_returns_empty(): void
    {
        // dailyCounts([], ...) === [] and pendingCorrections([]) === [].
    }
}
```

Write each test body with the seeded data named in the comments and assert the exact counts via `collect($result)->firstWhere('date', $date)`.

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=AttendanceReportDirectoryTest`  
Expected: FAIL because the contract/implementation do not exist.

- [ ] **Step 3: Create the contract**

Add the two methods and docblocks from the spec.

- [ ] **Step 4: Implement `dailyCounts()`**

1. Return `[]` for empty `$employeeIds`.
2. Build `employeeId => userId` from `EmployeeDirectory::findActiveByIds($employeeIds)`.
3. One query for non-rejected `ClockRecord` rows for those user ids in `$from..$to`; group by user and date; keep the earliest non-rejected `clock_in` and whether any row has `clock_out`.
4. For each date, call `shiftsOn($employeeIds, $date)` once and the bulk leave lookup once for the whole range.
5. Build one row per calendar day (`CarbonImmutable` loop):
   - `present` when the earliest clock-in exists.
   - `late` when present, shift exists, and parsed clock-in in the shift timezone is after shift start + grace.
   - `not_checked_out` when present and no row has `clock_out`.
   - `on_leave` when no clock-in, working day, approved leave, and `employment_start <= date`.
   - `absent` when no clock-in, working day, shift exists, no approved leave, and `employment_start <= date`.
6. Return rows in date order.

- [ ] **Step 5: Implement `pendingCorrections()`**

Return `[]` for an empty list. Query `ClockRecord` with `status = 'pending_review'` and `user_id IN` the mapped users. Order by `date` desc, `id` desc. Map `user_id` back to `employee_id` with the reverse map; skip unknown users. Return `clock_in` as ISO-8601 and `correction_reason` as `reason`.

- [ ] **Step 6: Bind the contract**

Add `$this->app->bind(AttendanceReportDirectory::class, EloquentAttendanceReportDirectory::class);` to `AttendanceServiceProvider::register()`.

- [ ] **Step 7: Run the test and confirm it passes**

Run: `php artisan test --filter=AttendanceReportDirectoryTest`  
Expected: PASS (10 tests).

- [ ] **Step 8: Commit**

```bash
git add app/Modules/Attendance/Contracts/AttendanceReportDirectory.php \
  app/Modules/Attendance/Infrastructure/Services/EloquentAttendanceReportDirectory.php \
  app/Modules/Attendance/AttendanceServiceProvider.php \
  tests/Feature/Attendance/AttendanceReportDirectoryTest.php
git commit -m "feat(attendance): add dashboard report directory"
```

---

### Task 6: `Reports` module and summary endpoint

**Files:**
- Modify: `config/hadirmetrik.php`
- Create: `app/Modules/Reports/Application/DashboardScope/DashboardScope.php`
- Create: `app/Modules/Reports/Application/DashboardScope/ResolveDashboardScope.php`
- Create: `app/Modules/Reports/Support/DashboardDate.php`
- Create: `app/Modules/Reports/Application/Summary/BuildDashboardSummary.php`
- Create: `app/Modules/Reports/Http/Controllers/HrDashboardController.php`
- Create: `routes/api/v1/reports.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/Api/V1/Hr/DashboardSummaryTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory`, `AttendanceReportDirectory`.
- Produces: `ResolveDashboardScope::execute(?int $divisionId): DashboardScope` (`$scope->ids`, `$scope->employees`), `DashboardDate::today(): string`, `BuildDashboardSummary::execute(?int $divisionId, ?string $date): array`.

- [ ] **Step 1: Add the reporting timezone config**

In `config/hadirmetrik.php`, add:

```php
'reporting' => [
    'timezone' => env('REPORTING_TIMEZONE', 'Asia/Jakarta'),
],
```

- [ ] **Step 2: Write the failing feature test**

```php
namespace Tests\Feature\Api\V1\Hr;

use App\Modules\Attendance\Infrastructure\Models\ClockRecord;
use App\Modules\Employees\Infrastructure\Models\EmployeeShiftAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesEmployeeData;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    use CreatesEmployeeData;
    use RefreshDatabase;

    public function test_returns_summary_for_a_division(): void
    {
        // Division A: one on-time check-in (with clock-out), one late check-in (no clock-out),
        // one employee on approved leave, one absent employee.
        // Division B: one employee with no clock-in.
        // Assert on 2026-12-07: total_employees 4, present 2, late 1, absent 1,
        // on_leave 1, not_checked_out 1 for division A.
    }

    public function test_division_filter_excludes_other_divisions(): void
    {
        // Same fixture; division B summary has total_employees 1 and present 0.
    }

    public function test_pending_sync_counts_as_present_and_weekend_is_not_absent(): void
    {
        // pending_sync check-in on 2026-12-05 (Saturday); assert present 1, absent 0.
    }

    public function test_defaults_to_today_and_rejects_invalid_input(): void
    {
        // CarbonImmutable::setTestNow('2026-12-07 09:00:00', 'Asia/Jakarta').
        // No date param => data.date = 2026-12-07.
        // date=2026-13-01 => 422; division_id=999 => 422.
    }

    public function test_employee_role_is_forbidden(): void
    {
        Sanctum::actingAs($this->makeEmployeeUser());
        $this->getJson('/api/v1/hr/dashboard/summary')->assertForbidden();
    }
}
```

Implement the fixture helper in the test class (`assignedEmployee`, `clockIn`, `approvedLeave`) following Task 5's pattern.

- [ ] **Step 3: Run the test and confirm it fails**

Run: `php artisan test --filter=DashboardSummaryTest`  
Expected: FAIL with 404 (route missing).

- [ ] **Step 4: Create `DashboardDate`**

```php
final class DashboardDate
{
    public static function today(): string;
    /** @return array{from: string, to: string} */
    public static function range(?string $from, ?string $to): array; // implemented in Task 7
}
```

`today()` returns `CarbonImmutable::now(config('hadirmetrik.reporting.timezone', 'Asia/Jakarta'))->toDateString()`.

- [ ] **Step 5: Create `DashboardScope` and `ResolveDashboardScope`**

`DashboardScope` is a `final readonly` class with `array $ids` and `array $employees` (`int => EmployeeSummary`). `ResolveDashboardScope::execute()`:
- `divisionId === null`: `EmployeeDirectory::activeEmployees()`.
- otherwise: `activeEmployeeIdsInDivision($divisionId)` then `findActiveByIds($ids)`.
- Return ids + a map keyed by employee id.

- [ ] **Step 6: Create `BuildDashboardSummary`**

Resolve the scope, default `$date` to `DashboardDate::today()`, call `AttendanceReportDirectory::dailyCounts($scope->ids, $date, $date)`, and return the first day merged with `date`, `division_id`, and `total_employees = count($scope->ids)`. Return zero counts when the scope is empty.

- [ ] **Step 7: Create the controller and routes**

`HrDashboardController::summary(Request $request): ApiResponse` validates `date` (`nullable|date_format:Y-m-d`) and `division_id` (`nullable|integer|exists:divisions,id`), calls the use case, returns `ApiResponse::success(...)`.

Create `routes/api/v1/reports.php` with the `hr/dashboard` prefix and the summary route; require it from `routes/api.php` after `admin.php`.

- [ ] **Step 8: Run the test and confirm it passes**

Run: `php artisan test --filter=DashboardSummaryTest`  
Expected: PASS (5 tests).

- [ ] **Step 9: Commit**

```bash
git add config/hadirmetrik.php app/Modules/Reports routes/api.php \
  routes/api/v1/reports.php tests/Feature/Api/V1/Hr/DashboardSummaryTest.php
git commit -m "feat(reports): add HR dashboard summary endpoint"
```

---

### Task 7: Attendance trend endpoint

**Files:**
- Modify: `app/Modules/Reports/Support/DashboardDate.php`
- Create: `app/Modules/Reports/Application/Trend/BuildAttendanceTrend.php`
- Modify: `app/Modules/Reports/Http/Controllers/HrDashboardController.php`
- Modify: `routes/api/v1/reports.php`
- Test: `tests/Feature/Api/V1/Hr/DashboardTrendTest.php`

**Interfaces:**
- Consumes: `ResolveDashboardScope`, `AttendanceReportDirectory::dailyCounts`.
- Produces: `DashboardDate::range(?string $from, ?string $to): array{from:string,to:string}`, `BuildAttendanceTrend::execute(?int $divisionId, ?string $from, ?string $to): array`.

- [ ] **Step 1: Write the failing feature test**

```php
public function test_returns_one_point_per_calendar_day(): void
{
    // 2026-12-05 (Sat) .. 2026-12-07 (Mon).
    // Assert data.days has 3 entries; 12-05 absent 0; 12-07 has the seeded counts.
}

public function test_rejects_ranges_longer_than_31_days(): void
{
    $this->getJson('/api/v1/hr/dashboard/attendance-trend?from=2026-11-01&to=2026-12-05')
        ->assertStatus(422)->assertJsonPath('errors.to.0', 'Rentang maksimal 31 hari.');
}

public function test_rejects_from_after_to(): void
{
    $this->getJson('/api/v1/hr/dashboard/attendance-trend?from=2026-12-08&to=2026-12-07')
        ->assertStatus(422);
}
```

Also assert that omitting both params defaults to today and returns one day.

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=DashboardTrendTest`  
Expected: FAIL with 404.

- [ ] **Step 3: Implement `DashboardDate::range()`**

```php
$to ??= $from ?? self::today();
$from ??= $to;
if ($from > $to) throw ValidationException::withMessages(['from' => 'Tanggal awal harus sebelum tanggal akhir.']);
if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 30) {
    throw ValidationException::withMessages(['to' => 'Rentang maksimal 31 hari.']);
}
return ['from' => $from, 'to' => $to];
```

- [ ] **Step 4: Implement `BuildAttendanceTrend`**

Resolve scope and range, call `dailyCounts($scope->ids, $from, $to)`, and return `from`, `to`, `division_id`, and `days` (empty counts when the scope is empty, but still one row per day).

- [ ] **Step 5: Add the controller action and route**

Validate `from`/`to` with `nullable|date_format:Y-m-d` and `division_id` with `nullable|integer|exists:divisions,id`; call the use case; return `ApiResponse::success(...)`.

- [ ] **Step 6: Run the test and confirm it passes**

Run: `php artisan test --filter=DashboardTrendTest`  
Expected: PASS (4 tests).

- [ ] **Step 7: Commit**

```bash
git add app/Modules/Reports routes/api/v1/reports.php tests/Feature/Api/V1/Hr/DashboardTrendTest.php
git commit -m "feat(reports): add HR attendance trend endpoint"
```

---

### Task 8: Approval queue endpoint

**Files:**
- Create: `app/Modules/Reports/Application/ApprovalQueue/BuildApprovalQueue.php`
- Modify: `app/Modules/Reports/Http/Controllers/HrDashboardController.php`
- Modify: `routes/api/v1/reports.php`
- Test: `tests/Feature/Api/V1/Hr/DashboardApprovalQueueTest.php`

**Interfaces:**
- Consumes: `ResolveDashboardScope`, `AttendanceReportDirectory::pendingCorrections`, `PendingLeaveDirectory::pendingRequests`, `PendingTaskReviewDirectory::pendingSubmissions`.
- Produces: `BuildApprovalQueue::execute(?int $divisionId): array` with `totals`, `attendance_corrections`, `leave_requests`, `task_submissions`.

- [ ] **Step 1: Write the failing feature test**

```php
public function test_returns_all_three_queues_with_names_and_totals(): void
{
    // One pending_review clock record, one submitted cuti with pending approval,
    // one pending task submission. Assert totals 1/1/1/all 3 and employee_name is set.
}

public function test_excludes_decided_items_and_lembur(): void
{
    // Approved leave, decided approval, reviewed submission, cancelled task, lembur => totals all 0.
}

public function test_applies_the_division_filter_and_caps_lists_at_20(): void
{
    // 21 pending corrections in division A, 1 in division B.
    // Division A => totals.attendance_corrections 21, count(list) 20.
    // Division B => totals.attendance_corrections 1.
}

public function test_employee_role_is_forbidden(): void
{
    // 403.
}
```

- [ ] **Step 2: Run the test and confirm it fails**

Run: `php artisan test --filter=DashboardApprovalQueueTest`  
Expected: FAIL with 404.

- [ ] **Step 3: Implement `BuildApprovalQueue`**

1. Resolve scope; call the three contracts with `$scope->ids`.
2. Map each row to the response shape; resolve `employee_name` from `$scope->employees`; drop rows whose employee is missing.
3. Compute totals **before** slicing, then `array_slice($list, 0, 20)`.
4. `totals.all = attendance_corrections + leave_requests + task_submissions`.

- [ ] **Step 4: Add the controller action and route**

Validate `division_id` only; return `ApiResponse::success(...)`.

- [ ] **Step 5: Run the test and confirm it passes**

Run: `php artisan test --filter=DashboardApprovalQueueTest`  
Expected: PASS (4 tests).

- [ ] **Step 6: Run the architecture and full backend suite**

Run:
```bash
php artisan test --filter=ModuleBoundaryTest
php artisan test
```
Expected: `ModuleBoundaryTest` PASS; full suite green (237 existing + new tests).

- [ ] **Step 7: Commit**

```bash
git add app/Modules/Reports routes/api/v1/reports.php tests/Feature/Api/V1/Hr/DashboardApprovalQueueTest.php
git commit -m "feat(reports): add HR approval queue endpoint"
```

---

### Task 9: Backend documentation

**Files:**
- Modify: `docs/architecture.md` (module list + dashboard API + `reports` module note)
- Modify: `docs/roadmap.md` (tick Phase 8 items delivered by this slice; leave export/live/geofence unchecked)
- Modify: `docs/openapi/app.yaml` (three paths + summary/trend/queue schemas)

- [ ] **Step 1: Update `architecture.md`**

Add `Reports` to the module list and document the three endpoints, the `AttendanceReportDirectory`/`PendingLeaveDirectory`/`PendingTaskReviewDirectory` contracts, the subset rule for late/not-checked-out, and the 31-day trend cap.

- [ ] **Step 2: Update `roadmap.md`**

Tick: summary counts, attendance trend, approval queue, date/division filters. Leave export, live/geofence, and the separate web dashboard unchecked.

- [ ] **Step 3: Update `openapi/app.yaml`**

Add the three paths and schemas. Validate the YAML parses:

```bash
php -r '$y = yaml_parse_file("docs/openapi/app.yaml"); echo is_array($y) ? "ok\n" : "bad\n";'
```

If the YAML extension is unavailable, use `ruby -e 'require "yaml"; YAML.load_file("docs/openapi/app.yaml"); puts "ok"'`.

- [ ] **Step 4: Check whitespace and commit**

```bash
git diff --check
git add docs/architecture.md docs/roadmap.md docs/openapi/app.yaml
git commit -m "docs: document phase 8 HR dashboard endpoints"
```

---

### Task 10: Flutter models and API methods

**Files:**
- Create: `lib/models/hr_dashboard.dart`
- Modify: `lib/api.dart`
- Test: `test/hr_dashboard_model_test.dart`
- Test: `test/hr_dashboard_api_test.dart`

**Interfaces:**
- Produces: `DashboardSummary`, `AttendanceTrend`, `AttendanceTrendPoint`, `ApprovalQueue`, `ApprovalItem` with `fromJson`.
- Produces: `Api.hrDashboardSummary`, `Api.hrDashboardTrend`, `Api.hrDashboardApprovalQueue`, `Api.hrEmployeeOptions`.

- [ ] **Step 1: Write the failing model test**

```dart
test('parses summary with numeric strings and nulls', () {
  final summary = DashboardSummary.fromJson({
    'date': '2026-12-05',
    'division_id': 3,
    'total_employees': '42',
    'present': 37,
    'late': '4',
    'absent': 2,
    'on_leave': 3,
    'not_checked_out': 5,
  });
  expect(summary.totalEmployees, 42);
  expect(summary.present, 37);
  expect(summary.late, 4);
});

test('parses trend days and queue lists', () {
  final trend = AttendanceTrend.fromJson({
    'from': '2026-12-04',
    'to': '2026-12-05',
    'division_id': null,
    'days': [
      {'date': '2026-12-04', 'present': 1, 'late': 0, 'absent': 0, 'on_leave': 0, 'not_checked_out': 0},
      {'date': '2026-12-05', 'present': 2, 'late': 1, 'absent': 0, 'on_leave': 0, 'not_checked_out': 1},
    ],
  });
  expect(trend.days, hasLength(2));
  expect(trend.days.last.present, 2);

  final queue = ApprovalQueue.fromJson({
    'totals': {'attendance_corrections': 1, 'leave_requests': 1, 'task_submissions': 1, 'all': 3},
    'attendance_corrections': [{'id': 1, 'employee_id': 7, 'employee_name': 'Rina', 'date': '2026-12-04', 'clock_in': null, 'reason': 'Lupa'}],
    'leave_requests': [{'id': 2, 'employee_id': 7, 'employee_name': 'Rina', 'request_type': 'cuti', 'category': 'tahunan', 'start_date': '2026-12-08', 'end_date': '2026-12-09', 'submitted_at': null}],
    'task_submissions': [{'id': 3, 'employee_id': 7, 'employee_name': 'Rina', 'task_id': 5, 'task_title': 'Stok', 'submitted_at': null}],
  });
  expect(queue.totals.all, 3);
  expect(queue.attendanceCorrections.single.reason, 'Lupa');
  expect(queue.taskSubmissions.single.taskTitle, 'Stok');
});
```

- [ ] **Step 2: Run the model test and confirm it fails**

Run: `flutter test test/hr_dashboard_model_test.dart`  
Expected: FAIL because the model file does not exist.

- [ ] **Step 3: Create `lib/models/hr_dashboard.dart`**

Implement the five classes with `factory .fromJson`. Use `_int(dynamic)` and `_string(dynamic)` helpers; tolerate nulls. `ApprovalQueue.totals` can be a small `ApprovalTotals` class with `attendanceCorrections`, `leaveRequests`, `taskSubmissions`, `all`.

- [ ] **Step 4: Write the failing API test**

```dart
test('sends date and division filters', () async {
  late Uri captured;
  Api.client = MockClient((request) async {
    captured = request.url;
    return http.Response(jsonEncode({'success': true, 'data': {}}), 200,
        headers: {'content-type': 'application/json'});
  });

  await Api.hrDashboardSummary(date: '2026-12-05', divisionId: 3);
  expect(captured.path, '/api/v1/hr/dashboard/summary');
  expect(captured.queryParameters, {'date': '2026-12-05', 'division_id': '3'});

  await Api.hrDashboardTrend(from: '2026-12-01', to: '2026-12-05', divisionId: 3);
  expect(captured.queryParameters['from'], '2026-12-01');
  expect(captured.queryParameters['to'], '2026-12-05');
});
```

- [ ] **Step 5: Run the API test and confirm it fails**

Run: `flutter test test/hr_dashboard_api_test.dart`  
Expected: FAIL because the methods do not exist.

- [ ] **Step 6: Add the API methods**

Build query strings with `Uri(queryParameters: params).query`, omit empty params, and call `get(...)`. `hrEmployeeOptions()` calls `get('/hr/employees/create-options')`.

- [ ] **Step 7: Run both tests and commit**

Run: `flutter test test/hr_dashboard_model_test.dart test/hr_dashboard_api_test.dart`  
Expected: PASS.

```bash
git add lib/models/hr_dashboard.dart lib/api.dart test/hr_dashboard_model_test.dart test/hr_dashboard_api_test.dart
git commit -m "feat: add HR dashboard models and API methods"
```

---

### Task 11: Wire `HrDashboard` to the API

**Files:**
- Modify: `lib/screens/hr_main.dart`
- Test: `test/hr_dashboard_test.dart`

**Interfaces:**
- Consumes: Task 10 models and API methods; existing widgets `Screen`, `PageHeader`, `Segmented`, `Pill`, `AppCard`, `CardTitle`, `Banner2`, `Bars`, `Loading`, `SkelList`, `EmptyState`, `showSheet`, `Shell.go(3)`.

- [ ] **Step 1: Write the failing widget test**

Mock `Api.client` with `MockClient` returning:
- `/hr/employees/create-options` → one division `{id: 3, name: 'Operasional'}`.
- `/hr/dashboard/summary` → `present: 37, late: 4, absent: 2, on_leave: 3, not_checked_out: 5`.
- `/hr/dashboard/attendance-trend` → 3 days with late `[0, 2, 4]`.
- `/hr/dashboard/approval-queue` → totals `2/3/4`, `all: 9`.

Tests:
```dart
testWidgets('renders real summary and approval totals', (tester) async {
  await tester.pumpWidget(const MaterialApp(home: HrDashboard()));
  await tester.pumpAndSettle();
  expect(find.text('37'), findsOneWidget);
  expect(find.text('4'), findsWidgets);
  expect(find.text('Antrean persetujuan'), findsOneWidget);
  expect(find.text('9'), findsOneWidget);
});

testWidgets('period and division changes resend the right query params', (tester) async {
  // tap 'Minggu Ini', then open filter and pick 'Operasional'; assert the last
  // summary request has from/to and division_id populated.
});

testWidgets('shows a retry banner on error and no mock numbers', (tester) async {
  // return 500 for summary; expect 'Gagal memuat dashboard' and no '186'.
});
```

- [ ] **Step 2: Run the widget test and confirm it fails**

Run: `flutter test test/hr_dashboard_test.dart`  
Expected: FAIL because the screen still renders mock numbers.

- [ ] **Step 3: Replace the mock data source**

In `_HrDashboardState`:
- Fields: `int _period = 0; int _divisionId = 0; DateTimeRange? _range; List<Map<String, dynamic>> _divisions = []; DashboardSummary? _summary; AttendanceTrend? _trend; ApprovalQueue? _queue; String? _error; bool _loading = true;`
- `initState` → `_load()`.
- `_load()`: fetch options + summary + trend + queue with `Future.wait`. Compute `from`/`to` from `_period`/`_range`. Set state; catch `ApiError` into `_error`.
- Keep the `PageHeader`; subtitle = `Hari ini · <fmtRange or date>`.
- Keep the `Segmented`; on change set `_period`, clear `_range`, call `_load()`.
- Keep the filter pill; show `_divisions` names. Filter sheet keeps the date range and division chips; drop the location section. Reset/Apply call `_load()`.
- Stat grid: use `_summary`; Hadir subtitle `'${late} terlambat · ${notCheckedOut} belum check-out'`; percentages guarded by `totalEmployees == 0`.
- Replace the "Tugas tim" card with "Antrean persetujuan": three `_stat` values; card `onTap` opens `_queueSheet()`.
- `_queueSheet()`: `showSheet` with `SheetHead('Antrean persetujuan')`, three sections listing up to 20 items (name + short detail), and a `Btn('Buka Persetujuan', onTap: () { Navigator.pop(ctx); Shell.go(3); })`.
- Trend card: if `_trend == null || _trend!.days.isEmpty || every late == 0` show `EmptyState(icon: LucideIcons.trendingUp, title: 'Belum ada keterlambatan', message: '...')`; otherwise `Bars(lateSeries, dayLabels, ...)` and a selected-bar toast with `present` and `late`.
- Delete the security incident banner, "Distribusi jam kerja", "Kehadiran per divisi", and "Aktivitas terbaru" blocks from this screen. Leave their widget classes in the file.
- Remove the mock notification-bell action, `activitySheet()`, and `_activity` from the dashboard; keep only the filter action in `PageHeader.actions`.
- Remove the `ListenableBuilder`/`app` dependency from `_HrDashboardState.build` (the dashboard no longer reads mock incidents).

- [ ] **Step 4: Run the widget test and fix until green**

Run: `flutter test test/hr_dashboard_test.dart`  
Expected: PASS (3 tests).

- [ ] **Step 5: Run the full Flutter checks**

Run:
```bash
flutter analyze
flutter test
```
Expected: analyze clean; all tests pass (100 existing + new).

- [ ] **Step 6: Commit in the Flutter repo**

```bash
git add lib/screens/hr_main.dart test/hr_dashboard_test.dart
git commit -m "feat(hr): wire dashboard to backend summary, trend, and approval queue"
```

---

### Task 12: Final verification and PRs

- [ ] **Step 1: Backend checks**

```bash
cd /Users/mac/Dev/hadirmetrik-backend
php artisan test
php artisan test --filter=ModuleBoundaryTest
git diff --check
```

Run Pint only on touched files:

```bash
vendor/bin/pint app/Modules/Employees/Contracts/EmployeeScheduleDirectory.php \
  app/Modules/Employees/Infrastructure/Services/EloquentEmployeeScheduleDirectory.php \
  app/Modules/Leave/Contracts/ApprovedLeaveDirectory.php \
  app/Modules/Leave/Contracts/PendingLeaveDirectory.php \
  app/Modules/Leave/Infrastructure/Services/EloquentApprovedLeaveDirectory.php \
  app/Modules/Leave/Infrastructure/Services/EloquentPendingLeaveDirectory.php \
  app/Modules/Leave/LeaveServiceProvider.php \
  app/Modules/Attendance/Contracts/AttendanceReportDirectory.php \
  app/Modules/Attendance/Infrastructure/Services/EloquentAttendanceReportDirectory.php \
  app/Modules/Attendance/AttendanceServiceProvider.php \
  app/Modules/Tasks/Contracts/PendingTaskReviewDirectory.php \
  app/Modules/Tasks/Infrastructure/Services/EloquentPendingTaskReviewDirectory.php \
  app/Modules/Tasks/TasksServiceProvider.php \
  app/Modules/Reports \
  tests/Feature/Employees/EmployeeScheduleDirectoryTest.php \
  tests/Feature/Leave \
  tests/Feature/Attendance/AttendanceReportDirectoryTest.php \
  tests/Feature/Tasks/PendingTaskReviewDirectoryTest.php \
  tests/Feature/Api/V1/Hr/DashboardSummaryTest.php \
  tests/Feature/Api/V1/Hr/DashboardTrendTest.php \
  tests/Feature/Api/V1/Hr/DashboardApprovalQueueTest.php
```

Re-run `php artisan test` if Pint changed anything.

- [ ] **Step 2: Flutter checks**

```bash
cd /Users/mac/Dev/HadirMetrik
flutter analyze
flutter test
```

- [ ] **Step 3: Push and open PRs**

Backend PR base `feature/payroll-absence-deduction` (retarget to `main` after PR #46 merges):

```bash
git push -u origin feature/phase-8-hr-dashboard
gh pr create --base feature/payroll-absence-deduction \
  --title "feat: Phase 8 HR dashboard backend" \
  --body "Implements the summary, attendance-trend, and approval-queue endpoints from docs/superpowers/specs/2026-12-05-phase-8-hr-dashboard-design.md. Stacked on #46; retarget to main after #46 merges."
```

Flutter PR base `main`:

```bash
git push -u origin feature/hr-dashboard-api
gh pr create --base main \
  --title "feat: connect HR dashboard to backend" \
  --body "Wires the existing HR dashboard layout to /hr/dashboard/summary, /attendance-trend, and /approval-queue. Keeps the current visual language and removes cards that had no backend source."
```

- [ ] **Step 4: Report**

Post the final test counts, PR links, and any remaining follow-ups (export, live/geofence, per-division matrix, working-hours distribution, activity feed).

---

## Self-Review Notes

- Spec coverage: contracts (Tasks 1–5), all three endpoints (Tasks 6–8), docs (Task 9), Flutter models/API/layout/tests (Tasks 10–11), verification and PRs (Task 12).
- Review Focus tests live in Tasks 5 and 11 (grace boundary, duplicate records, no shift, weekend, all-zero trend).
- No database migration is required; the plan does not touch `clock_records.date` semantics.
- Stacked-PR note is explicit because PR #46 owns the absence/approved-leave contracts this plan builds on.
