# Phase 7 Payroll Backend Implementation Plan

> **Status:** Selesai (2026-11-30); backend merged di PR #43, dilanjutkan potongan/PDF/supersede di PR #45. Checkbox di bawah dipertahankan sebagai catatan historis.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver the first payroll vertical slice: HR creates a payroll period, generates draft salary statements from active compensation and approved overtime, reviews and approves them, then publishes them idempotently; employees can read only their own published statements.

**Architecture:** Add a new `App\Modules\Payroll` module using the repo's modular-monolith conventions. Cross-module reads go through published contracts: `EmployeeDirectory` (extended with `activeEmployees()` and `userId`), a new `EmployeeCompensationDirectory`, a new `Leave\Contracts\ApprovedOvertimeDirectory`, and a new `Notification\Contracts\NotificationDispatcher`. `hr.role` gates HR endpoints; object-level authorization for employees lives in the query scope (`employee_id` + `status = published`), never in client input. State transitions are enforced in application services, not accepted from the client.

**Tech Stack:** PHP 8.4, Laravel 13, PostgreSQL 17 (production), SQLite in-memory tests, PHPUnit feature tests.

**Spec:** `docs/architecture.md` §4.13, §5.16, §6.4 (`payroll_periods` through `salary_publication_events`), §7.4, §7.11; `docs/adr/0012-*.md` (frozen salary statements); `docs/roadmap.md` Phase 7.

## Global Constraints

- API prefix is `/api/v1`; every response uses `App\Shared\Http\ApiResponse`.
- A module may only import another module through its `Contracts` namespace (`tests/Architecture/ModuleBoundaryTest.php`).
- `payroll_periods.period` format is `YYYY-MM` and unique.
- `payroll_periods.status`: `draft`, `reviewed`, `approved`, `published`.
- `salary_statements.status`: `draft`, `reviewed`, `published`, `superseded`, `cancelled`.
- `salary_components.kind`: `earning` or `deduction`; `source`: `compensation`, `attendance`, `request`, `manual`.
- Money is stored as `decimal(15,2)`; JSON responses format money as strings with exactly 2 decimals (`number_format($value, 2, '.', '')`).
- `net_salary = total_earnings - total_deductions`; a negative net must be rejected before persisting.
- Generate reads compensation effective on `ends_on` and approved overtime inside `[starts_on, ends_on]`.
- **Automatic lateness/absence deduction is out of scope for this slice.** HR adds deductions explicitly through the manual adjustment endpoint, which requires an explanation. Do not invent late-penalty rules here.
- Publish requires an `Idempotency-Key` header containing a UUID; replaying the same key must not create a second publication event or duplicate notifications.
- Published periods and statements are immutable; this slice has no supersede endpoint.
- Notification category for salary is `gaji`; `push_status` is `skipped` because push delivery is not implemented.
- Do not commit `.env`, `.superpowers/`, `..env.un~`, or `search_key_permutations.py`.
- Do not run Pint across the whole repo; format only new files.

## Review Focus

1. Employee A requests employee B's statement id → `404`, not `403` and never the payload.
2. Publishing twice with the same `Idempotency-Key` → one event, one notification per employee, `replayed: true` on the second call.
3. Generating a period for an employee without an active compensation → skipped and counted, no zero-value statement.
4. A non-HR user calls any `/hr/payroll-*` or `/hr/salary-*` endpoint → `403`.
5. Publishing while any statement is still `draft` → `409 PERIOD_NOT_READY`, with no statement or period mutation.
6. A deduction that would make `net_salary` negative → `422`, with no component persisted.

---

### Task 1: Payroll schema, period creation, and HR listing

**Files:**
- Create: `database/migrations/2026_11_30_100000_create_payroll_tables.php`
- Create: `app/Modules/Payroll/Infrastructure/Models/PayrollPeriod.php`
- Create: `app/Modules/Payroll/Infrastructure/Models/SalaryStatement.php`
- Create: `app/Modules/Payroll/Infrastructure/Models/SalaryComponent.php`
- Create: `app/Modules/Payroll/Infrastructure/Models/SalaryPublicationEvent.php`
- Create: `app/Modules/Payroll/PayrollServiceProvider.php`
- Create: `app/Modules/Payroll/Application/Exceptions/PeriodNotFound.php`
- Create: `app/Modules/Payroll/Application/Exceptions/PeriodStateConflict.php`
- Create: `app/Modules/Payroll/Http/Presenters/PayrollPeriodPresenter.php`
- Create: `app/Modules/Payroll/Http/Controllers/HrPayrollPeriodController.php`
- Create: `routes/api/v1/payroll.php`
- Modify: `routes/api.php`
- Modify: `bootstrap/providers.php`
- Test: `tests/Feature/Api/V1/Hr/PayrollPeriodTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory::findByUserId(int $userId): ?EmployeeSummary`.
- Produces: `PayrollPeriod` constants `STATUS_DRAFT`, `STATUS_REVIEWED`, `STATUS_APPROVED`, `STATUS_PUBLISHED`; `PayrollPeriodPresenter::period(PayrollPeriod $period): array<string, mixed>`; `POST /api/v1/hr/payroll-periods`; `GET /api/v1/hr/payroll-periods`.

- [ ] **Step 1: Write the failing feature test**

Create `tests/Feature/Api/V1/Hr/PayrollPeriodTest.php` with these tests:
- `test_hr_creates_draft_payroll_period_with_default_pay_date`
- `test_period_must_be_unique_and_valid_yyyy_mm`
- `test_employee_cannot_manage_payroll_periods`
- `test_hr_lists_periods_with_statement_counts`

Key assertions:
```php
$response = $this->postJson('/api/v1/hr/payroll-periods', [
    'period' => '2026-10',
    'starts_on' => '2026-10-01',
    'ends_on' => '2026-10-31',
]);

$response->assertStatus(201)
    ->assertJsonPath('data.period.period', '2026-10')
    ->assertJsonPath('data.period.status', 'draft')
    ->assertJsonPath('data.period.pay_date', '2026-10-25');
$this->assertDatabaseHas('payroll_periods', ['period' => '2026-10', 'status' => 'draft']);
```
Duplicate `period` → `422` with `assertJsonValidationErrors('period')`. Employee role → `403`.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=PayrollPeriodTest`
Expected: FAIL because the route and tables do not exist.

- [ ] **Step 3: Add the migration and models**

Create the four tables from `docs/architecture.md` §6.4 with these choices:
- `payroll_periods`: `period` `string(7)` unique; `starts_on`, `ends_on`, `pay_date` dates; `status` `string(16)` default `draft`; `approved_by`/`published_by` nullable FKs to `users` with `nullOnDelete`; `approved_at`/`published_at` `timestampTz`; `timestampsTz()`.
- `salary_statements`: FKs to `payroll_periods` (`restrictOnDelete`), `employees` (`restrictOnDelete`), `employee_compensations` (`restrictOnDelete`); `version` unsigned small int default 1; `supersedes_statement_id` nullable self-FK `restrictOnDelete` and unique; `currency` `string(3)` default `IDR`; totals `decimal(15,2)` default 0; `status` `string(16)` default `draft`; `flags` json default `[]`; `reviewed_by` nullable FK users; `reviewed_at`/`published_at`; `timestampsTz()`.
- Partial unique index via `DB::statement` only when `DB::getDriverName()` is `sqlite` or `pgsql`:
  `CREATE UNIQUE INDEX one_live_statement ON salary_statements (employee_id, payroll_period_id) WHERE status NOT IN ('superseded','cancelled')`.
- `salary_components`: FK `salary_statement_id` cascade; `kind`, `code`, `label`, `explanation`, `quantity`, `rate`, `amount`, `source`, `source_ref`, `sort_order`; unique `(salary_statement_id, code, source_ref)`; `timestampsTz()`.
- `salary_publication_events`: FKs to period (`restrictOnDelete`), nullable statement (`restrictOnDelete`), `actor_user_id` (`restrictOnDelete`); `action` `string(32)`; `statement_count` nullable integer; `idempotency_key` `string(36)` unique nullable; `recorded_at` `timestampTz()->useCurrent()`.

Models: fillable fields, casts (`dates`, `decimals`, `flags` array, timestamps), and relations. `PayrollPeriod` has `statements(): HasMany`; `SalaryStatement` has `period()`, `components()`; `SalaryPublicationEvent` sets `public $timestamps = false`. Add `PayrollPeriod::defaultPayDate(string $period): string` returning day `config('hadirmetrik.payroll.pay_date_day', 25)` clamped to the month length.

- [ ] **Step 4: Implement creation and listing, register routes and provider**

`HrPayrollPeriodController::store` validates:
```php
'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', 'unique:payroll_periods,period'],
'starts_on' => ['required', 'date'],
'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
'pay_date' => ['nullable', 'date'],
```
Create with `status = draft` and `pay_date` defaulted via `PayrollPeriod::defaultPayDate()`. Return `201` with `data.period`.

`index` returns `data.periods` ordered by `period` descending, each with `statement_count` (count of non-superseded/non-cancelled statements).

Add to `routes/api/v1/payroll.php` inside `auth:sanctum`, `password.changed`, `hr.role`:
```php
Route::get('payroll-periods', [HrPayrollPeriodController::class, 'index']);
Route::post('payroll-periods', [HrPayrollPeriodController::class, 'store']);
```
Require the file from `routes/api.php`, register `PayrollServiceProvider` in `bootstrap/providers.php`, and add `config/hadirmetrik.php`:
```php
'payroll' => [
    'pay_date_day' => (int) env('PAYROLL_PAY_DATE_DAY', 25),
    'overtime_hourly_rate' => (float) env('PAYROLL_OVERTIME_HOURLY_RATE', 40000),
    'overtime_flag_hours' => (float) env('PAYROLL_OVERTIME_FLAG_HOURS', 20),
],
```

- [ ] **Step 5: Run the test to verify it passes**

Run: `php artisan test --filter=PayrollPeriodTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_11_30_100000_create_payroll_tables.php app/Modules/Payroll routes routes/api.php bootstrap/providers.php config/hadirmetrik.php tests/Feature/Api/V1/Hr/PayrollPeriodTest.php
git commit -m "feat(payroll): add period schema and HR period management"
```

---

### Task 2: Compensation and overtime contracts, generate draft statements

**Files:**
- Create: `app/Modules/Employees/Contracts/EmployeeCompensationDirectory.php`
- Create: `app/Modules/Employees/Contracts/Data/EmployeeCompensationSnapshot.php`
- Create: `app/Modules/Employees/Infrastructure/Services/EloquentEmployeeCompensationDirectory.php`
- Modify: `app/Modules/Employees/Contracts/EmployeeDirectory.php`
- Modify: `app/Modules/Employees/Contracts/Data/EmployeeSummary.php`
- Modify: `app/Modules/Employees/Infrastructure/Services/EloquentEmployeeDirectory.php`
- Modify: `app/Modules/Employees/EmployeesServiceProvider.php`
- Create: `app/Modules/Leave/Contracts/ApprovedOvertimeDirectory.php`
- Create: `app/Modules/Leave/Contracts/Data/ApprovedOvertime.php`
- Create: `app/Modules/Leave/Infrastructure/Services/EloquentApprovedOvertimeDirectory.php`
- Modify: `app/Modules/Leave/LeaveServiceProvider.php`
- Create: `app/Modules/Payroll/Application/GenerateStatements/GenerateStatements.php`
- Create: `app/Modules/Payroll/Http/Presenters/SalaryStatementPresenter.php`
- Modify: `app/Modules/Payroll/Http/Controllers/HrPayrollPeriodController.php`
- Modify: `routes/api/v1/payroll.php`
- Modify: `tests/Support/CreatesEmployeeData.php`
- Test: `tests/Feature/Api/V1/Hr/PayrollGenerateTest.php`

**Interfaces:**
- Produces: `EmployeeDirectory::activeEmployees(): array` (`list<EmployeeSummary>`); `EmployeeSummary::$userId` (nullable, last constructor argument); `EmployeeCompensationDirectory::activeFor(int $employeeId, string $onDate): ?EmployeeCompensationSnapshot`; `ApprovedOvertimeDirectory::approvedOvertimeFor(int $employeeId, string $fromDate, string $toDate): array` (`list<ApprovedOvertime>`).
- Produces: `GenerateStatements::execute(PayrollPeriod $period, int $actorUserId): array{generated:int, skipped_without_compensation:int}`; `SalaryStatementPresenter::summary(SalaryStatement $statement): array<string, mixed>`; `SalaryStatementPresenter::detail(SalaryStatement $statement): array<string, mixed>`.
- Consumes: `AuditLogger`, `EmployeeDirectory`, `EmployeeCompensationDirectory`, `ApprovedOvertimeDirectory`.

- [ ] **Step 1: Write the failing feature test**

Add `makeCompensation(Employee $employee, array $attributes = []): EmployeeCompensation` to `Tests\Support\CreatesEmployeeData`, defaulting to:
```php
[
    'currency' => 'IDR',
    'base_salary' => 5000000,
    'transport_allowance' => 400000,
    'meal_allowance' => 550000,
    'effective_from' => '2026-01-01',
]
```

`tests/Feature/Api/V1/Hr/PayrollGenerateTest.php` tests:
- `test_generate_creates_draft_statement_from_compensation_and_approved_overtime`
- `test_generate_skips_employees_without_active_compensation`
- `test_generate_flags_overtime_above_twenty_hours`
- `test_generate_replaces_previous_drafts`
- `test_generate_is_rejected_after_period_is_approved`
- `test_hr_lists_period_statements_with_employee_names`

For the first test, create an active employee with compensation, an approved `lembur` request of 6 hours dated inside the period, call `POST /api/v1/hr/payroll-periods/{id}/generate`, then assert:
```php
$response->assertOk()
    ->assertJsonPath('data.generated', 1)
    ->assertJsonPath('data.skipped_without_compensation', 0);

$this->assertDatabaseHas('salary_statements', [
    'employee_id' => $employee->id,
    'status' => 'draft',
    'total_earnings' => 6190000,
    'total_deductions' => 0,
    'net_salary' => 6190000,
]);
$this->assertDatabaseHas('salary_components', [
    'code' => 'overtime',
    'quantity' => 6,
    'rate' => 40000,
    'amount' => 240000,
    'source' => 'request',
]);
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=PayrollGenerateTest`
Expected: FAIL because the generate route and contracts do not exist.

- [ ] **Step 3: Add the cross-module contracts and test helper**

`EmployeeCompensationSnapshot` is a `final readonly` class with `int $id`, `int $employeeId`, `string $currency`, `float $baseSalary`, `float $transportAllowance`, `float $mealAllowance`.

`EloquentEmployeeCompensationDirectory::activeFor()` filters `effective_from <= $onDate` and `effective_to IS NULL OR effective_to >= $onDate`, orders by `effective_from` desc then `id` desc, and maps decimals to floats.

Add `activeEmployees()` to `EmployeeDirectory` and implement it as `where('employment_status', '!=', 'terminated')->with('division')->get()`. Add `?int $userId = null` as the last `EmployeeSummary` constructor parameter and pass `$employee->user_id` in `toSummary()`.

`ApprovedOvertime` is `final readonly` with `int $requestId`, `string $date`, `float $hours`. `EloquentApprovedOvertimeDirectory` queries `AdministrativeRequest` where type `lembur`, status `approved`, `overtime_date` between the dates, and returns entries.

Bind both new directories in their module providers.

- [ ] **Step 4: Implement generate and statement listing**

`GenerateStatements::execute` runs inside `DB::transaction`:
1. Throw `PeriodStateConflict('...', 'PERIOD_NOT_READY')` unless `$period->status === draft`.
2. If any statement in the period is not `draft`, throw the same conflict (do not wipe reviewed work).
3. Delete existing draft statements for the period (components cascade).
4. For each `EmployeeDirectory::activeEmployees()`, resolve `activeFor($employee->id, $period->ends_on->toDateString())`; count and skip when null.
5. Create a draft statement with the compensation id/currency/version 1.
6. Add earnings `base_salary`, `transport`, `meal` (only when amount > 0) with `source = compensation`, labels `Gaji Pokok`, `Tunjangan Transport`, `Tunjangan Makan`.
7. For each approved overtime entry, add `code = overtime`, `source = request`, `source_ref = (string) $entry->requestId`, `quantity = hours`, `rate = config('hadirmetrik.payroll.overtime_hourly_rate')`, `amount = round(hours * rate, 2)`, explanation `"{$hours} jam × Rp {$rate}"`. Sum total overtime hours; append flag `overtime_over_20h` when above `config('hadirmetrik.payroll.overtime_flag_hours')`.
8. Recalculate totals with `SalaryStatement::recalculateTotals()` (sum `amount` by kind, net = earnings - deductions, save).
9. Audit `payroll_period.generated` with `statement_count`.

Add `SalaryStatement::recalculateTotals(): void` and `addFlag(string $flag): void` (append unique).

Add `POST /hr/payroll-periods/{id}/generate` and `GET /hr/payroll-periods/{id}/statements` to `routes/api/v1/payroll.php`. The list returns `data.statements` with id, employee (`id`, `name`, `employee_number`, `division`), status, totals, flags, and `data.period`.

- [ ] **Step 5: Run the test to verify it passes**

Run: `php artisan test --filter=PayrollGenerateTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Employees app/Modules/Leave app/Modules/Payroll routes/api/v1/payroll.php tests/Support/CreatesEmployeeData.php tests/Feature/Api/V1/Hr/PayrollGenerateTest.php
git commit -m "feat(payroll): generate draft statements from compensation and overtime"
```

---

### Task 3: Employee salary statement read endpoints

**Files:**
- Create: `app/Modules/Payroll/Http/Controllers/EmployeeSalaryStatementController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/App/SalaryStatementTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory::findByUserId()`/`findById()`, `SalaryStatementPresenter::summary()`, `SalaryStatementPresenter::detail()`.
- Produces: `GET /api/v1/salary-statements`; `GET /api/v1/salary-statements/{id}`.

- [ ] **Step 1: Write the failing feature test**

Tests:
- `test_employee_lists_only_own_published_statements`
- `test_employee_cannot_read_another_employees_statement`
- `test_employee_cannot_read_draft_statement`
- `test_employee_without_employee_record_gets_empty_list`
- `test_statement_detail_includes_components_and_net_salary`

Key assertions:
```php
$this->getJson('/api/v1/salary-statements')
    ->assertOk()
    ->assertJsonCount(1, 'data.statements')
    ->assertJsonPath('data.statements.0.period', '2026-10')
    ->assertJsonPath('data.statements.0.net_salary', '6190000.00');

$this->getJson("/api/v1/salary-statements/{$otherStatement->id}")
    ->assertNotFound();
```
Detail asserts `data.statement.earnings` has `base_salary`, `data.statement.net_salary`, and no components from another statement.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=SalaryStatementTest`
Expected: FAIL because the routes do not exist.

- [ ] **Step 3: Implement the employee endpoints**

Inside the `auth:sanctum`, `password.changed` group in `routes/api/v1/payroll.php`:
```php
Route::get('salary-statements', [EmployeeSalaryStatementController::class, 'index']);
Route::get('salary-statements/{id}', [EmployeeSalaryStatementController::class, 'show'])->whereNumber('id');
```

`index` resolves the employee from the authenticated user (return an empty `statements` array when none), then queries `SalaryStatement` where `employee_id` matches and `status = published`, ordered by period desc. Return summaries only.

`show` queries the same scope plus `id`; on miss throw `StatementNotFound` (404). Return detail with earnings/deductions separated, formatted amounts, `employee` block from `EmployeeDirectory::findById()`, `flags`, and `published_at`.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=SalaryStatementTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Payroll routes/api/v1/payroll.php tests/Feature/Api/V1/App/SalaryStatementTest.php
git commit -m "feat(payroll): expose published salary statements to employees"
```

---

### Task 4: Review statements and approve periods

**Files:**
- Create: `app/Modules/Payroll/Application/ReviewStatement/ReviewSalaryStatement.php`
- Create: `app/Modules/Payroll/Application/ApprovePeriod/ApprovePayrollPeriod.php`
- Create: `app/Modules/Payroll/Application/Exceptions/StatementNotFound.php`
- Create: `app/Modules/Payroll/Application/Exceptions/StatementStateConflict.php`
- Create: `app/Modules/Payroll/Http/Controllers/HrSalaryStatementController.php`
- Modify: `app/Modules/Payroll/Http/Controllers/HrPayrollPeriodController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/Hr/PayrollReviewApproveTest.php`

**Interfaces:**
- Produces: `ReviewSalaryStatement::execute(int $statementId, int $actorUserId): SalaryStatement`; `ApprovePayrollPeriod::execute(int $periodId, int $actorUserId): PayrollPeriod`.
- Produces: `POST /api/v1/hr/salary-statements/{id}/review`; `POST /api/v1/hr/payroll-periods/{id}/approve`.

- [ ] **Step 1: Write the failing feature test**

Tests:
- `test_hr_reviews_a_draft_statement`
- `test_reviewing_an_already_reviewed_statement_conflicts`
- `test_approve_requires_every_statement_reviewed`
- `test_approve_marks_period_approved_when_all_statements_reviewed`
- `test_approve_rejects_empty_period`
- `test_employee_cannot_review_or_approve`

Key assertions:
```php
$this->postJson("/api/v1/hr/salary-statements/{$statement->id}/review")
    ->assertOk()
    ->assertJsonPath('data.statement.status', 'reviewed');
$this->assertDatabaseHas('salary_statements', [
    'id' => $statement->id, 'status' => 'reviewed', 'reviewed_by' => $hr->id,
]);

$this->postJson("/api/v1/hr/payroll-periods/{$period->id}/approve")
    ->assertStatus(409)
    ->assertJsonPath('errors.code.0', 'PERIOD_NOT_READY');
```

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=PayrollReviewApproveTest`
Expected: FAIL because the routes do not exist.

- [ ] **Step 3: Implement review and approval guards**

`ReviewSalaryStatement`: find statement or throw `StatementNotFound`; require `draft` (otherwise `StatementStateConflict` with code `STATE_NOT_TRANSITIONABLE`); set `status = reviewed`, `reviewed_by`, `reviewed_at`; audit `salary.reviewed`.

`ApprovePayrollPeriod`: find period or throw `PeriodNotFound`; require status `draft` (or `reviewed`); load statements excluding `superseded`/`cancelled`; require at least one; require every one to be `reviewed`, else throw `PeriodStateConflict` with code `PERIOD_NOT_READY`; set `status = approved`, `approved_by`, `approved_at`; audit `payroll_period.approved`.

Add routes inside the HR group; return `data.statement` for review and `data.period` for approve. Add `statementCount` to the period presenter.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=PayrollReviewApproveTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Payroll routes/api/v1/payroll.php tests/Feature/Api/V1/Hr/PayrollReviewApproveTest.php
git commit -m "feat(payroll): review statements and approve payroll periods"
```

---

### Task 5: Publish period with idempotency, audit, and notifications

**Files:**
- Create: `app/Modules/Notification/Contracts/NotificationDispatcher.php`
- Create: `app/Modules/Notification/Infrastructure/Services/DatabaseNotificationDispatcher.php`
- Modify: `app/Modules/Notification/NotificationServiceProvider.php`
- Create: `app/Modules/Payroll/Application/PublishPeriod/PublishPayrollPeriod.php`
- Modify: `app/Modules/Payroll/Http/Controllers/HrPayrollPeriodController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/Hr/PayrollPublishTest.php`

**Interfaces:**
- Produces: `NotificationDispatcher::send(int $userId, string $category, string $title, ?string $body = null, ?array $data = null): void`.
- Produces: `PublishPayrollPeriod::execute(int $periodId, int $actorUserId, string $idempotencyKey): array{period:PayrollPeriod, statement_count:int, notifications_queued:int, replayed:bool}`.
- Produces: `POST /api/v1/hr/payroll-periods/{id}/publish`.

- [ ] **Step 1: Write the failing feature test**

Tests:
- `test_publish_marks_period_and_statements_published`
- `test_publish_writes_publication_event_and_audit_log`
- `test_publish_sends_one_salary_notification_per_employee_with_user_account`
- `test_publish_replays_same_idempotency_key_without_duplicates`
- `test_publish_requires_approved_period`
- `test_publish_rejects_period_with_draft_statements`
- `test_publish_requires_idempotency_key_uuid`
- `test_publish_rejects_second_key_for_published_period`

Key assertions:
```php
$response = $this->withHeader('Idempotency-Key', $key)
    ->postJson("/api/v1/hr/payroll-periods/{$period->id}/publish", ['confirm' => true]);

$response->assertOk()
    ->assertJsonPath('data.status', 'published')
    ->assertJsonPath('data.statement_count', 1)
    ->assertJsonPath('data.notifications_queued', 1)
    ->assertJsonPath('data.replayed', false);

$this->assertDatabaseHas('salary_publication_events', [
    'payroll_period_id' => $period->id,
    'action' => 'period.published',
    'statement_count' => 1,
    'idempotency_key' => $key,
]);
$this->assertDatabaseHas('notifications', [
    'user_id' => $user->id,
    'category' => 'gaji',
    'push_status' => 'skipped',
]);
```
Replay asserts `replayed: true`, `notifications_queued: 0`, and `assertDatabaseCount('notifications', 1)` / `assertDatabaseCount('salary_publication_events', 1)`.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=PayrollPublishTest`
Expected: FAIL because the route and dispatcher do not exist.

- [ ] **Step 3: Add the notification contract and dispatcher**

`DatabaseNotificationDispatcher::send` creates `Notification` with the given user/category/title/body/data, `read_at = null`, and `push_status = Notification::STATUS_SKIPPED`. Bind the contract in `NotificationServiceProvider`.

- [ ] **Step 4: Implement idempotent publish**

Validation in the controller: `Idempotency-Key` header required and UUID, `confirm` accepted boolean (default `true`).

`PublishPayrollPeriod::execute` runs inside `DB::transaction`:
1. Find period or throw `PeriodNotFound`.
2. If a `salary_publication_events` row exists with this key, return `replayed: true` with the stored `statement_count`, `notifications_queued = 0`, current period.
3. Require `status = approved`, else `PeriodStateConflict` with code `PERIOD_NOT_READY`.
4. Require at least one `reviewed` statement and no statement outside `reviewed`/`published` (a draft statement means `PERIOD_NOT_READY`).
5. Update all `reviewed` statements to `published` with `published_at = now()`; verify at least one.
6. Update period to `published` with `published_by`/`published_at`.
7. Create `SalaryPublicationEvent` action `period.published`, statement_count, actor, key.
8. Audit `salary.published` with period and statement_count.
9. For each published statement, resolve the employee through `EmployeeDirectory::findById()` and send a notification when `userId` is not null: category `gaji`, title `Slip gaji terbit`, body `Slip gaji periode {period} sudah tersedia.`, data `['type' => 'salary', 'id' => $statement->id]`.
10. Return counts.

Response: `data.period`, `data.status`, `data.published_at`, `data.statement_count`, `data.notifications_queued`, `data.replayed`.

- [ ] **Step 5: Run the test to verify it passes**

Run: `php artisan test --filter=PayrollPublishTest`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add app/Modules/Notification app/Modules/Payroll routes/api/v1/payroll.php tests/Feature/Api/V1/Hr/PayrollPublishTest.php
git commit -m "feat(payroll): publish periods idempotently with notifications"
```

---

### Task 6: Manual salary adjustments

**Files:**
- Create: `app/Modules/Payroll/Application/AddAdjustment/AddSalaryAdjustment.php`
- Modify: `app/Modules/Payroll/Http/Controllers/HrSalaryStatementController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/Hr/SalaryAdjustmentTest.php`

**Interfaces:**
- Produces: `AddSalaryAdjustment::execute(int $statementId, array $input, int $actorUserId): SalaryStatement` where `$input` has `kind`, `label`, `amount`, `explanation`.
- Produces: `POST /api/v1/hr/salary-statements/{id}/adjustments`.

- [ ] **Step 1: Write the failing feature test**

Tests:
- `test_hr_adds_earning_and_deduction_adjustments_and_totals_are_recalculated`
- `test_adjustment_requires_an_explanation`
- `test_adjustment_rejects_non_positive_amount`
- `test_adjustment_rejects_negative_net_salary`
- `test_adjustment_rejects_reviewed_statement`

Key assertions:
```php
$this->postJson("/api/v1/hr/salary-statements/{$statement->id}/adjustments", [
    'kind' => 'deduction',
    'label' => 'Keterlambatan',
    'amount' => 50000,
    'explanation' => '2 × Rp 25.000',
])->assertOk();

$this->assertDatabaseHas('salary_components', [
    'salary_statement_id' => $statement->id,
    'kind' => 'deduction',
    'code' => 'manual_adjustment',
    'source' => 'manual',
    'amount' => 50000,
]);
$this->assertDatabaseHas('salary_statements', [
    'id' => $statement->id,
    'total_deductions' => 50000,
    'net_salary' => 6140000,
]);
```
Negative net case: deduction `7000000` → `422`, `assertDatabaseCount('salary_components', 4)` unchanged.

- [ ] **Step 2: Run the test to verify it fails**

Run: `php artisan test --filter=SalaryAdjustmentTest`
Expected: FAIL because the route does not exist.

- [ ] **Step 3: Implement adjustments**

Controller validates `kind` in `earning,deduction`, `label` required max 100, `amount` numeric `gt:0`, `explanation` required min 3. `AddSalaryAdjustment` requires statement status `draft` (else `StatementStateConflict`), checks that a deduction would not push net below zero after recalculation (throw `ValidationException::withMessages(['amount' => [...]])` before inserting), inserts a component with `code = manual_adjustment`, `source = manual`, `sort_order = max + 1`, calls `recalculateTotals()` and `addFlag('manual_adjustment')`, and audits `salary.adjusted`. Return `data.statement` detail.

- [ ] **Step 4: Run the test to verify it passes**

Run: `php artisan test --filter=SalaryAdjustmentTest`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Modules/Payroll routes/api/v1/payroll.php tests/Feature/Api/V1/Hr/SalaryAdjustmentTest.php
git commit -m "feat(payroll): allow explained manual salary adjustments"
```

---

### Task 7: OpenAPI contract, roadmap, and full verification

**Files:**
- Modify: `docs/openapi/app.yaml`
- Modify: `docs/roadmap.md`

**Interfaces:**
- Consumes: all routes from Tasks 1–6.
- Produces: documented contract for payroll endpoints and updated phase status.

- [ ] **Step 1: Document payroll endpoints in `app.yaml`**

Add tag `Payroll` and paths:
- `GET /api/v1/salary-statements`
- `GET /api/v1/salary-statements/{id}`
- `GET /api/v1/hr/payroll-periods`
- `POST /api/v1/hr/payroll-periods`
- `POST /api/v1/hr/payroll-periods/{id}/generate`
- `GET /api/v1/hr/payroll-periods/{id}/statements`
- `POST /api/v1/hr/payroll-periods/{id}/approve`
- `POST /api/v1/hr/payroll-periods/{id}/publish` with required `Idempotency-Key` header
- `POST /api/v1/hr/salary-statements/{id}/review`
- `POST /api/v1/hr/salary-statements/{id}/adjustments`

Add schemas `PayrollPeriod`, `SalaryStatementSummary`, `SalaryStatementDetail`, `SalaryComponent`, `SalaryStatementListResponse`, `PayrollPeriodListResponse`, `PayrollGenerateResponse`, `PayrollPublishResponse`, `CreatePayrollPeriodRequest`, `SalaryAdjustmentRequest`.

- [ ] **Step 2: Update `docs/roadmap.md`**

Record Phase 7 backend slice completion with the limits: no automatic lateness/absence rule, no PDF/signed URL, no supersede endpoint, no Flutter salary screens yet. Note manual adjustments cover explicit deductions.

- [ ] **Step 3: Run the full suite and lint the YAML**

Run:
```bash
php artisan test
npx --yes @redocly/cli lint docs/openapi/app.yaml
```
Expected: all tests pass; Redocly reports the document as valid (warnings allowed).

- [ ] **Step 4: Commit**

```bash
git add docs/openapi/app.yaml docs/roadmap.md
git commit -m "docs(payroll): document payroll contract and phase status"
```

---

## Execution Handoff

- Run `php artisan test` after every task, not only the filtered test.
- Keep one commit per task so the PR history matches the plan.
- After Task 7, push the branch and open a PR; verify CI green before merging.
- Flutter salary screens are a separate follow-up plan.
