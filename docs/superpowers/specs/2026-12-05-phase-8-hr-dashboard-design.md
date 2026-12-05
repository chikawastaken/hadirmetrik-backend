# Design: Phase 8 — HR Dashboard (Backend → Flutter)

**Date:** 2026-12-05  
**Author:** Backend + Flutter team  
**Status:** Approved by human partner (2026-12-05) — implementation follows the plan produced from this document  
**Related:** `docs/roadmap.md` Phase 8, `docs/architecture.md`, PR #46 (absence deduction contracts), HadirMetrik `lib/screens/hr_main.dart`

## Intent & Why

The HR dashboard in the Flutter app (`HrDashboard` in `lib/screens/hr_main.dart`) currently renders hard-coded attendance numbers, a fake trend series, and mock approval counts. HR cannot use it to make decisions because none of the numbers come from Laravel.

This slice connects the existing dashboard layout to real data:

- HR sees today's attendance summary (present, late, absent, on leave, not checked out) for all employees or one division.
- HR sees a daily attendance trend for the selected range.
- HR sees how many attendance corrections, leave/izin requests, and task submissions are waiting for a decision.

The Flutter layout stays recognisable: same `PageHeader`, `Segmented` period control, filter pill, stat-card grid, and bar-chart card. Only the data source and the cards that have no backend source change.

## Goals

| Goal | Description |
|------|-------------|
| **Summary** | `GET /api/v1/hr/dashboard/summary` returns counts for one date, optionally filtered by division. |
| **Trend** | `GET /api/v1/hr/dashboard/attendance-trend` returns one point per calendar day for a range of at most 31 days. |
| **Approval queue** | `GET /api/v1/hr/dashboard/approval-queue` returns totals plus a capped list for attendance corrections, leave/izin requests, and task submissions. |
| **Flutter wiring** | `HrDashboard` reads the three endpoints, keeps the existing visual language, and works with the existing division/date filters. |
| **Module boundary** | A new read-only `Reports` module consumes other modules only through `Contracts` namespaces. |

## Non-Goals

- CSV/Excel export (`/hr/dashboard/export`) — later Phase 8 slice.
- Live attendance map, geofence status, and precise coordinates — later slice with its own privacy/permission design.
- Per-division attendance matrix, working-hours distribution, and recent-activity feed — not backed by this slice; removed from the dashboard for now and tracked as follow-up.
- Granular permissions beyond `hr.role` — unchanged in this slice.
- A separate web dashboard client.
- Changing how `clock_records.date` is written (see Known Limitation).
- Push/websocket updates; the dashboard refreshes on open, on filter change, and on pull-to-refresh.

## Definitions

These rules are the contract between backend and Flutter. All counts are integers.

| Term | Definition |
|------|------------|
| **Population** | Employees with `employment_status != 'terminated'`. With `division_id`, only employees in that division. |
| **Working day** | Monday–Friday, from `hadirmetrik.payroll.working_days` (default `1,2,3,4,5`). |
| **Present** | An employee has a `clock_records` row on the date with `clock_in != null` and `status != 'rejected'`. `pending_sync` counts as present. |
| **Late** | Present and `clock_in > shift start + late_grace_minutes` (default 5), using the employee's shift assignment for that date. Late is a subset of present. |
| **Absent** | Working day, employee is past `employment_start`, has a shift assignment, has no `clock_in`, and has no approved cuti/izin on that date. |
| **On leave** | Working day with an approved cuti/izin request covering the date and no `clock_in`. If the employee clocked in, the day counts as present, not on leave. |
| **Not checked out** | Present and `clock_out == null`. Subset of present. |
| **Total employees** | Size of the population. It is not expected to equal `present + absent + on_leave` because employees without a shift assignment are not classified as absent. |
| **Today** | `CarbonImmutable::now(config('hadirmetrik.reporting.timezone'))->toDateString()`, default timezone `Asia/Jakarta`. An explicit `date`, `from`, or `to` always wins. |

## Architecture & Module Boundary

`ModuleBoundaryTest` only allows another module's `Contracts` namespace to cross a boundary. The Flutter/API side therefore talks to a new `Reports` module that owns no tables and only composes published contracts.

```
Reports (HTTP + Application)
  ├── Employees\Contracts\EmployeeDirectory
  ├── Attendance\Contracts\AttendanceReportDirectory      (new)
  ├── Leave\Contracts\PendingLeaveDirectory                (new)
  └── Tasks\Contracts\PendingTaskReviewDirectory           (new)

Attendance\Contracts\AttendanceReportDirectory
  └── Eloquent implementation reads ClockRecord, shifts, and
      Leave\Contracts\ApprovedLeaveDirectory (same module as today).
```

No database migration is required.

## Published Contracts

### New: `App\Modules\Attendance\Contracts\AttendanceReportDirectory`

```php
interface AttendanceReportDirectory
{
    /**
     * One entry per calendar day from $from to $to, inclusive.
     *
     * @param  list<int>  $employeeIds
     * @return list<array{
     *     date: string,
     *     present: int,
     *     late: int,
     *     absent: int,
     *     on_leave: int,
     *     not_checked_out: int
     * }>
     */
    public function dailyCounts(array $employeeIds, string $from, string $to): array;

    /**
     * @param  list<int>  $employeeIds  returns [] when the list is empty
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     date: string,
     *     clock_in: ?string,
     *     correction_reason: ?string
     * }>
     */
    public function pendingCorrections(array $employeeIds): array;
}
```

Implementation notes for `EloquentAttendanceReportDirectory`:

- Resolve `employee_id → user_id` once from `EmployeeDirectory`.
- Load `clock_records` for all relevant `user_id`s in one query, grouped by user and date. A date may have more than one row; the first row with `clock_in` wins.
- For each date in the range, call `EmployeeScheduleDirectory::shiftsOn($employeeIds, $date)` once. The bulk shift rule stays inside the `Employees` module; no `Infrastructure` class crosses the boundary. A 31-day range therefore adds at most 31 small queries, not one per employee per day.
- Load approved leave via the new bulk method below. A date is on leave only when no clock-in exists.
- Absent requires a shift assignment, matching `EloquentAbsenceDirectory`.
- `pendingCorrections` filters `status = 'pending_review'`, orders by `date` desc then `id` desc, and maps `user_id` back to `employee_id`. Rows whose employee is not in `$employeeIds` are skipped.

### Modify: `App\Modules\Employees\Contracts\EmployeeScheduleDirectory`

Add a bulk, single-date lookup so `Attendance` never imports `EmployeeShiftAssignment`:

```php
/**
 * @param  list<int>  $employeeIds
 * @return array<int, ScheduledShift>  employee id => shift; missing keys mean no shift that day
 */
public function shiftsOn(array $employeeIds, string $date): array;
```

`EloquentEmployeeScheduleDirectory` implements it with one query: assignments for `$employeeIds` effective on `$date`, eager-load `shift`, order by `effective_from` desc, and keep the first assignment per employee (latest wins). `shiftOn()` stays unchanged.

### New: `App\Modules\Leave\Contracts\PendingLeaveDirectory`

```php
interface PendingLeaveDirectory
{
    /**
     * @param  list<int>  $employeeIds  returns [] when the list is empty
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     request_type: string,
     *     category: ?string,
     *     start_date: string,
     *     end_date: string,
     *     submitted_at: ?string
     * }>
     */
    public function pendingRequests(array $employeeIds): array;
}
```

Only requests with `request_type IN ('cuti', 'izin')`, `status IN ('submitted', 'under_review')`, **and** at least one `request_approvals` row with `status = 'pending'` are returned. Order by `submitted_at` desc, then `id` desc. Overtime (`lembur`) is intentionally excluded: the dashboard card is labelled "Cuti/Izin", and overtime has its own approval flow. This means the dashboard total can be lower than the existing Approvals screen, which still includes `lembur`.

### New: `App\Modules\Tasks\Contracts\PendingTaskReviewDirectory`

```php
interface PendingTaskReviewDirectory
{
    /**
     * @param  list<int>  $employeeIds  returns [] when the list is empty
     * @return list<array{
     *     id: int,
     *     employee_id: int,
     *     task_id: int,
     *     task_title: string,
     *     submitted_at: ?string
     * }>
     */
    public function pendingSubmissions(array $employeeIds): array;
}
```

Returns `task_submissions.review_status = 'pending'` rows whose assignment and task are not cancelled. Order by `submitted_at` desc, then `id` desc.

All three queue contracts take the already-resolved active/division-scoped employee IDs. The `Reports` layer passes that list, so a pending item belonging to a terminated employee never appears and `employee_name` is always a non-null string. An empty list returns an empty result.

After collecting queue rows, the presenter resolves names from the same `DashboardScope` employee map; any row whose employee is missing is dropped defensively.

### Modify: `App\Modules\Leave\Contracts\ApprovedLeaveDirectory`

Add a bulk method so the attendance report does not run one query per employee:

```php
/**
 * @param  list<int>  $employeeIds
 * @return array<int, list<string>>  employee id => ISO dates (Y-m-d)
 */
public function approvedDatesByEmployee(array $employeeIds, string $from, string $to): array;
```

Keep `approvedDatesFor()` unchanged. `EloquentApprovedLeaveDirectory` implements the bulk method with one query and reuses the same date-expansion logic.

## Backend API Surface

All routes are under `routes/api/v1/reports.php`, mounted from `routes/api.php`, and use `auth:sanctum`, `password.changed`, and `hr.role`. Responses always use the `ApiResponse` envelope.

### `GET /api/v1/hr/dashboard/summary`

Query parameters:

| Name | Type | Rules |
|------|------|-------|
| `date` | string | optional, `date_format:Y-m-d`, defaults to today |
| `division_id` | int | optional, `exists:divisions,id` |

Response `data`:

```json
{
  "date": "2026-12-05",
  "division_id": 3,
  "total_employees": 42,
  "present": 37,
  "late": 4,
  "absent": 2,
  "on_leave": 3,
  "not_checked_out": 5
}
```

`late` and `not_checked_out` are subsets of `present`.

### `GET /api/v1/hr/dashboard/attendance-trend`

Query parameters:

| Name | Type | Rules |
|------|------|-------|
| `from` | string | optional, `date_format:Y-m-d`, defaults to `to` |
| `to` | string | optional, `date_format:Y-m-d`, defaults to `from` / today |
| `division_id` | int | optional, `exists:divisions,id` |

Validation:

- `from <= to`.
- The inclusive span must be at most 31 days; otherwise `422` with `errors.to = ["Rentang maksimal 31 hari."]`.
- When both are absent, both default to today.

Response `data`:

```json
{
  "from": "2026-11-29",
  "to": "2026-12-05",
  "division_id": null,
  "days": [
    {
      "date": "2026-11-29",
      "present": 0,
      "late": 0,
      "absent": 0,
      "on_leave": 0,
      "not_checked_out": 0
    },
    {
      "date": "2026-11-30",
      "present": 35,
      "late": 3,
      "absent": 1,
      "on_leave": 2,
      "not_checked_out": 0
    }
  ]
}
```

Every calendar day in the range is present in `days`, including weekends (`absent = 0` on non-working days).

### `GET /api/v1/hr/dashboard/approval-queue`

Query parameters:

| Name | Type | Rules |
|------|------|-------|
| `division_id` | int | optional, `exists:divisions,id` |

Lists are capped at 20 items each; `totals` counts everything before the cap.

Response `data`:

```json
{
  "division_id": null,
  "totals": {
    "attendance_corrections": 2,
    "leave_requests": 3,
    "task_submissions": 4,
    "all": 9
  },
  "attendance_corrections": [
    {
      "id": 11,
      "employee_id": 7,
      "employee_name": "Rina Pratiwi",
      "date": "2026-12-04",
      "clock_in": "2026-12-04T08:12:00+07:00",
      "reason": "Lupa clock-out"
    }
  ],
  "leave_requests": [
    {
      "id": 21,
      "employee_id": 7,
      "employee_name": "Rina Pratiwi",
      "request_type": "cuti",
      "category": "tahunan",
      "start_date": "2026-12-08",
      "end_date": "2026-12-09",
      "submitted_at": "2026-12-04T10:00:00+07:00"
    }
  ],
  "task_submissions": [
    {
      "id": 31,
      "employee_id": 7,
      "employee_name": "Rina Pratiwi",
      "task_id": 5,
      "task_title": "Laporan stok mingguan",
      "submitted_at": "2026-12-04T11:30:00+07:00"
    }
  ]
}
```

Employee names are resolved once through `EmployeeDirectory`; no cross-module model import.

## Backend Class Layout

```
app/Modules/Reports/
  Application/
    DashboardScope/DashboardScope.php
    DashboardScope/ResolveDashboardScope.php
    Summary/BuildDashboardSummary.php
    Trend/BuildAttendanceTrend.php
    ApprovalQueue/BuildApprovalQueue.php
  Http/
    Controllers/HrDashboardController.php
  Support/DashboardDateRange.php
routes/api/v1/reports.php
```

`HrDashboardController` has three actions: `summary`, `attendanceTrend`, `approvalQueue`. Each validates query params, calls its use case, and returns `ApiResponse::success(...)`. `DashboardDateRange` parses and defaults `from`/`to` and enforces the 31-day cap.

No new service provider is required; bindings stay in the owning modules:

- `AttendanceServiceProvider` binds `AttendanceReportDirectory`.
- `LeaveServiceProvider` binds `PendingLeaveDirectory`.
- `TasksServiceProvider` binds `PendingTaskReviewDirectory`.

## Flutter Surface & Layout

### New models: `lib/models/hr_dashboard.dart`

- `DashboardSummary` — `date`, `divisionId`, `totalEmployees`, `present`, `late`, `absent`, `onLeave`, `notCheckedOut`.
- `AttendanceTrendPoint` — `date`, `present`, `late`, `absent`, `onLeave`, `notCheckedOut`.
- `AttendanceTrend` — `from`, `to`, `divisionId`, `List<AttendanceTrendPoint> days`.
- `ApprovalQueue` — `totals`, `List<ApprovalItem> attendanceCorrections`, `leaveRequests`, `taskSubmissions`.
- `ApprovalItem` — common `id`, `employeeName`; optional `date`, `reason`, `requestType`, `category`, `startDate`, `endDate`, `taskTitle`, `submittedAt`.

Parsing tolerates numeric strings and missing optional fields.

### New API methods: `lib/api.dart`

```dart
static Future<Map<String, dynamic>> hrDashboardSummary({String? date, int? divisionId});
static Future<Map<String, dynamic>> hrDashboardTrend({String? from, String? to, int? divisionId});
static Future<Map<String, dynamic>> hrDashboardApprovalQueue({int? divisionId});
static Future<Map<String, dynamic>> hrEmployeeOptions(); // GET /hr/employees/create-options
```

### `HrDashboard` changes (`lib/screens/hr_main.dart`)

Keep the existing screen skeleton and widgets. Replace the mock data source:

| Existing element | Change |
|------------------|--------|
| `PageHeader('Dashboard', …)` | Keep. Subtitle uses the selected date and a generic greeting (no hard-coded "Sari"). Keep only the filter action; remove the mock notification-bell action and its `activitySheet`/`_activity` data from this slice. |
| `Segmented(['Hari Ini','Minggu Ini','Bulan Ini'])` | Keep. Maps to date ranges: today, Monday→today, first-of-month→today. The stat cards are a snapshot of the **range end**; the trend covers the whole range. For a custom range the stat cards show the last day of that range. |
| Division filter pill + filter sheet | Keep. Division options come from `GET /hr/employees/create-options`; store `division_id`, not a name index. Keep the custom `DateTimeRange` picker. Remove the work-location control from this slice because the backend has no location filter yet. |
| Stat grid (Hadir/Terlambat/Absen/Izin-Cuti) | Keep the 2×2 `AppCard` grid. Values come from `DashboardSummary`. Hadir subtitle shows `late` late and `not_checked_out` not checked out. Absen/Izin subtitles show percentages of `total_employees` when it is non-zero. |
| "Tugas tim" card | Replace with **"Antrean persetujuan"** using `ApprovalQueue.totals`: Koreksi presensi, Cuti/Izin, Tugas. The card is informational: tapping it opens a read-only bottom sheet listing the loaded queue items (employee + detail) with a "Buka Persetujuan" button that calls `Shell.go(3)`. Do not map the correction stat to `LiveMonitor`, which is still a mock security screen. |
| "Tren keterlambatan" card | Keep. `Bars` series = `late` per day; selected-bar toast also mentions `present` for that day. Weekday labels come from `days`. Title stays "Tren keterlambatan". |
| "Distribusi jam kerja", "Kehadiran per divisi", "Aktivitas terbaru" | Remove from the dashboard in this slice; they have no data source. Their widget classes remain for future slices. |
| Security incident `Banner2` | Remove from the dashboard; the live/security monitor is a separate slice. |

Loading, empty, and error states:

- While loading, keep the existing `Loading`/`SkelList` pattern keyed by `(dateRange, divisionId)`.
- On error, show a `Banner2` with `Tone.danger`, the API message, and a retry action. Do not render stale mock numbers.
- If `total_employees == 0`, show a neutral empty banner ("Belum ada karyawan pada filter ini") instead of dividing by zero.

Refresh: pull-to-refresh re-runs the three calls plus options.

## Edge Cases

- Division filter on a division with no employees → all counts `0`, trend points all `0`, queue lists empty.
- Employee without a user account → can still be in `total_employees`, never present/late/absent (no clock records), and never in the correction queue.
- Clock record with no shift assignment → present, never late.
- Approved leave on a weekend → not counted as on leave (weekend is not a working day).
- Clock-in plus approved leave on the same day → present.
- Multiple clock records on one date → first clock-in wins; one presence per employee per day.
- `pending_sync`, `synced`, and `pending_review` records with `clock_in` all count as present; only `rejected` is excluded.
- Task submission whose assignment/task was cancelled → excluded.
- Leave request with no pending approval (already decided) → excluded.
- Non-HR user → `403`; guest → `401`.

## Testing

### Backend (PHPUnit, `RefreshDatabase`, `CreatesEmployeeData`)

- `tests/Feature/Api/V1/Hr/DashboardSummaryTest.php`
  - present/late/absent/on-leave/not-checked-out counts on a weekday.
  - `pending_sync` counts as present.
  - an employee who clocked in is not counted absent or on leave.
  - division filter excludes other divisions.
  - weekend is never absent.
  - employee without a shift is not absent.
  - HR-only authorization.
- `tests/Feature/Api/V1/Hr/DashboardTrendTest.php`
  - one point per calendar day, correct per-day counts, weekends included with zero absences.
  - custom `from`/`to` respected.
  - more than 31 days → `422`; `from > to` → `422`.
- `tests/Feature/Api/V1/Hr/DashboardApprovalQueueTest.php`
  - pending correction, submitted leave with pending approval, pending task submission appear with names and totals.
  - approved leave, decided approval, reviewed submission, and cancelled task are excluded.
  - division filter applies to all three lists.
  - lists cap at 20 while totals stay complete.
- `ModuleBoundaryTest` must stay green.
- Run `php artisan test`; do not run Pint over the whole repo, only touched files.

### Flutter (`flutter test`)

- `test/hr_dashboard_model_test.dart` — parses summary, trend, and queue payloads, including numeric strings and missing optionals.
- `test/hr_dashboard_test.dart` — mock `Api.client` with `MockClient`:
  - renders summary numbers and approval totals from the API.
  - switching period/division issues the expected query params.
  - error response shows the retry banner and no mock numbers.
- Run `flutter analyze` and `flutter test`; all existing tests must stay green.

## Known Limitation

`clock_records.date` is currently written with `now()->format('Y-m-d')` in the application timezone (`UTC`). Around midnight in `Asia/Jakarta` the stored attendance date can differ from the local date. This slice reads the stored `date` as-is and does not change clock-in writes. Normalising attendance dates to the shift timezone is a separate change with its own migration/backfill and is out of scope here.

## Decisions Made by the Builder (check these while reading)

1. Late and not-checked-out are subsets of present, not separate totals.
2. Absence still requires a shift assignment, mirroring `EloquentAbsenceDirectory`; employees without a schedule are not labelled absent.
3. The approval queue returns 20 items per list with full totals; this is enough for the dashboard card and keeps the payload small.
4. Unbacked dashboard cards (division matrix, working-hours distribution, recent activity, security banner) are removed for this slice rather than left as fake data.
5. The work-location filter is removed for this slice because no endpoint supports it yet.
6. The default reporting timezone is configurable via `hadirmetrik.reporting.timezone` (`Asia/Jakarta`), while stored clock dates remain unchanged.
7. Shift lookup for the report uses a new bulk `EmployeeScheduleDirectory::shiftsOn()` instead of reimplementing assignment resolution in `Attendance`; the module boundary stays intact and the cost is at most one small query per day, not per employee-day.
8. The Cuti/Izin queue excludes `lembur`; the dashboard card is specifically about leave/permission.
9. Queue contracts receive the already-resolved active employee IDs, so terminated employees are excluded and `employee_name` is always present.
10. Stat cards snapshot the range end; the trend covers the whole range.
11. The approval-queue card opens a read-only detail sheet plus a link to the existing `Approvals` tab instead of navigating to the mock `LiveMonitor` screen.
