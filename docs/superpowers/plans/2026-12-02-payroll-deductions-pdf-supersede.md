# Payroll Auto Deductions, PDF, and Supersede Implementation Plan

> **Status:** Selesai (2026-12-02); backend merged di PR #45. Checkbox di bawah dipertahankan sebagai catatan historis.

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Generate automatic late-arrival deductions, serve employee payslips as short-lived signed PDF URLs, and allow HR to replace a published statement with a corrected version.

**Architecture:** Payroll keeps its module boundary by reading lateness through a new `Attendance` contract. `GenerateStatements` adds one `late_penalty` deduction component per statement when the employee was late on at least one day. Superseding marks the old published statement `superseded`, clones it into a new `draft` version, and a new per-statement publish endpoint releases that version with a notification. PDFs are rendered on demand and exposed only through a signed URL.

**Tech Stack:** Laravel 13, PHP 8.4, PostgreSQL/SQLite, PHPUnit 12, barryvdh/laravel-dompdf.

**Spec:** `docs/architecture.md` §6.4 (`salary_statements`, `salary_components`, `salary_publication_events`), §7.1, ADR 0012, and `docs/roadmap.md` Phase 7.

## Global Constraints

- Late deduction rule: Rp 25.000 per day when check-in is later than shift start + 5 minutes. Only lateness is deducted; absences are not.
- Statement after `published` is immutable except through supersede.
- One live statement per `(employee_id, payroll_period_id)`; old version must be marked `superseded` in the same transaction that creates its replacement.
- A replacement starts as `draft`, must be reviewed, then published through the per-statement endpoint.
- Every monetary total is recalculated by the server with `recalculateTotals()`.
- Employee PDF access is owner-only; the download route uses a short-lived signed URL (10 minutes).
- Do not run Pint over the whole repo; format only touched files.
- All new endpoints use the `ApiResponse` envelope and existing `ApiException` subclasses.

## Review Focus

- Check-in exactly 5 minutes after start must not create a deduction.
- A clock record without a matching shift assignment must be ignored, not crash generation.
- Superseding a statement that already has a replacement must return 409, never a DB unique-index 500.
- A signed PDF URL must not leak another employee's slip, and an expired/tampered URL must be rejected.
- An employee without a user account or without clock records must generate normally with no deduction.

---

### Task 1: Automatic late deduction during statement generation

**Files:**
- Create: `app/Modules/Attendance/Contracts/LateArrivalDirectory.php`
- Create: `app/Modules/Attendance/Infrastructure/Services/EloquentLateArrivalDirectory.php`
- Modify: `app/Modules/Attendance/AttendanceServiceProvider.php` (or the provider that binds Attendance contracts)
- Modify: `config/hadirmetrik.php`
- Modify: `app/Modules/Payroll/Application/GenerateStatements/GenerateStatements.php`
- Test: `tests/Feature/Api/V1/Hr/PayrollLateDeductionTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory::findById(int $id): ?EmployeeSummary`, `EmployeeSummary::$userId`, `ClockRecord`, `EmployeeShiftAssignment`.
- Produces: `LateArrivalDirectory::lateDatesFor(int $employeeId, string $from, string $to): array` returning `list<string>` of `Y-m-d` dates.

- [ ] **Step 1: Write the failing feature test**

Create `PayrollLateDeductionTest` extending `Tests\TestCase` with `RefreshDatabase` and `CreatesEmployeeData`. Reuse the period/overtime helpers style from `PayrollGenerateTest`. Tests:

```php
public function test_generate_adds_one_late_penalty_component_for_late_check_ins(): void
public function test_check_in_exactly_within_grace_is_not_deducted(): void
public function test_clock_record_without_shift_assignment_is_ignored(): void
public function test_employee_without_user_account_is_not_deducted(): void
```

For the first test: employee `user_id` set, shift 08:00, assignment effective 2026-10-01..2026-10-31, `clock_records` on 2026-10-06 at `2026-10-06 08:06:00` and 2026-10-07 at `2026-10-07 08:20:00`. Expect a component with `code = late_penalty`, `kind = deduction`, `source = attendance`, `quantity = 2`, `rate = 25000`, `amount = 50000`, and `flags` containing `late_deduction`; `total_deductions = 50000`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=PayrollLateDeductionTest`
Expected: FAIL because no `late_penalty` component exists (assertion failure), not a syntax error.

- [ ] **Step 3: Implement the contract and implementation**

`LateArrivalDirectory::lateDatesFor(int $employeeId, string $from, string $to): array`. `EloquentLateArrivalDirectory`:
1. Find the employee's `user_id`; return `[]` when null.
2. Query `ClockRecord` for that user between both dates with `whereNotNull('clock_in')`.
3. Load `EmployeeShiftAssignment` rows overlapping `[$from, $to]` with their `shift`.
4. Per record, pick the assignment whose `effective_from <= date` and `effective_to` is null or `>= date`, highest `effective_from`. Skip when none.
5. Build shift start with `CarbonImmutable::parse($date.' '.$shift->start_time)` and compare `clock_in > start + late_grace_minutes`; collect the date when late.
6. Bind the contract in the Attendance service provider.

Add to `config/hadirmetrik.php` under `payroll`:

```php
'late_penalty_amount' => (float) env('PAYROLL_LATE_PENALTY_AMOUNT', 25000),
'late_grace_minutes' => (int) env('PAYROLL_LATE_GRACE_MINUTES', 5),
```

- [ ] **Step 4: Add the deduction to `GenerateStatements`**

Inject `LateArrivalDirectory $lateArrivals`. After overtime components and before `recalculateTotals()`, compute `$lateDates = $this->lateArrivals->lateDatesFor($employee->id, $period->starts_on->toDateString(), $period->ends_on->toDateString());`. When non-empty:

```php
$rate = (float) config('hadirmetrik.payroll.late_penalty_amount', 25000);

SalaryComponent::create([
    'salary_statement_id' => $statement->id,
    'kind' => SalaryComponent::KIND_DEDUCTION,
    'code' => 'late_penalty',
    'label' => 'Potongan Keterlambatan',
    'explanation' => sprintf('%d hari × Rp %s', count($lateDates), number_format($rate, 0, '.', '')),
    'quantity' => count($lateDates),
    'rate' => $rate,
    'amount' => round(count($lateDates) * $rate, 2),
    'source' => SalaryComponent::SOURCE_ATTENDANCE,
    'sort_order' => $sort++,
]);

$statement->addFlag('late_deduction');
```

After `recalculateTotals()`, add `negative_net_salary` when `net_salary < 0` (flag only, do not reject).

- [ ] **Step 5: Run test to verify it passes**

Run: `php artisan test --filter=PayrollLateDeductionTest`
Expected: PASS.

- [ ] **Step 6: Run payroll regression tests**

Run: `php artisan test --filter=Payroll`
Expected: PASS (existing generate/publish tests still green).

- [ ] **Step 7: Commit**

```bash
git add app/Modules/Attendance app/Modules/Payroll/Application/GenerateStatements config/hadirmetrik.php tests/Feature/Api/V1/Hr/PayrollLateDeductionTest.php
git commit -m "feat(payroll): deduct late arrivals during statement generation"
```

---

### Task 2: Supersede and per-statement publish

**Files:**
- Create: `app/Modules/Payroll/Application/SupersedeStatement/SupersedeSalaryStatement.php`
- Create: `app/Modules/Payroll/Application/PublishStatement/PublishSalaryStatement.php`
- Modify: `app/Modules/Payroll/Http/Controllers/HrSalaryStatementController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/Hr/SalarySupersedeTest.php`

**Interfaces:**
- Consumes: `SalaryStatement`, `SalaryComponent`, `SalaryPublicationEvent`, `NotificationDispatcher`, `AuditLogger`.
- Produces: `SupersedeSalaryStatement::execute(int $statementId, int $actorUserId): SalaryStatement`; `PublishSalaryStatement::execute(int $statementId, int $actorUserId): SalaryStatement`.
- Produces: `POST /api/v1/hr/salary-statements/{id}/supersede` and `POST /api/v1/hr/salary-statements/{id}/publish`.

- [ ] **Step 1: Write the failing feature test**

Tests:

```php
public function test_supersede_creates_a_draft_replacement_and_marks_the_old_statement_superseded(): void
public function test_supersede_rejects_a_statement_that_is_not_published(): void
public function test_supersede_rejects_a_statement_that_already_has_a_replacement(): void
public function test_hr_publishes_the_replacement_version_with_a_notification(): void
public function test_employee_only_sees_the_replacement_after_it_is_published(): void
```

Assertions for the first: old status `superseded`; replacement `version = 2`, `status = draft`, `supersedes_statement_id = old.id`, same totals, same component count, and rows in `salary_publication_events` (`action = statement.superseded`) and `audit_logs` (`action = salary.superseded`).

For the publish test: replacement is reviewed first (`review` endpoint or model update), then `POST .../publish` returns the statement as `published`, writes `statement.published`, and sends one `gaji` notification.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=SalarySupersedeTest`
Expected: FAIL because the routes do not exist (404).

- [ ] **Step 3: Implement `SupersedeSalaryStatement`**

Inside `DB::transaction`:
1. Find the statement or throw `StatementNotFound`.
2. Require `status === published`, else `StatementStateConflict('Hanya slip published yang dapat digantikan.')`.
3. Reject when `SalaryStatement::where('supersedes_statement_id', $id)->exists()` with `StatementStateConflict`.
4. Update old: `status = superseded`.
5. Create a new statement copying `payroll_period_id`, `employee_id`, `employee_compensation_id`, `currency`, totals, and `flags`; set `version = old.version + 1`, `supersedes_statement_id = old.id`, `status = draft`.
6. Clone every component with the same columns and `sort_order`.
7. Call `recalculateTotals()`.
8. Write `SalaryPublicationEvent` (`action = statement.superseded`, `salary_statement_id = old.id`, `actor_user_id`, `recorded_at = now()`).
9. Audit `salary.superseded` on the old statement with `replacement_id`.
10. Return the new statement with `period` and `components`.

- [ ] **Step 4: Implement `PublishSalaryStatement`**

Inside `DB::transaction`:
1. Find the statement or throw `StatementNotFound`.
2. Require `status === reviewed`, else `StatementStateConflict('Hanya slip yang sudah ditinjau yang dapat dipublikasikan.')`.
3. Require its period to be `published`, else `PeriodStateConflict('Periode belum dipublikasikan.', 'PERIOD_NOT_READY')`.
4. Update `status = published`, `published_at = now()`.
5. Write `SalaryPublicationEvent` (`action = statement.published`, `salary_statement_id`, actor).
6. Notify the employee when `EmployeeDirectory::findById(...)->userId` is not null with category `gaji`, title `Slip gaji diperbarui`, body `Slip gaji periode {period} versi {version} sudah tersedia.`, data `['type' => 'salary', 'id' => $statement->id]`.
7. Audit `salary.published`.
8. Return the fresh statement with `period` and `components`.

- [ ] **Step 5: Add controller methods and routes**

In `HrSalaryStatementController`, inject both use cases and add `supersede(Request $request, int $id)` and `publish(Request $request, int $id)`, both returning `ApiResponse::success(['statement' => $this->presenter->detail($statement)], '<message>')`.

Routes inside the HR group:

```php
Route::post('salary-statements/{id}/supersede', [HrSalaryStatementController::class, 'supersede'])->whereNumber('id');
Route::post('salary-statements/{id}/publish', [HrSalaryStatementController::class, 'publish'])->whereNumber('id');
```

- [ ] **Step 6: Run test to verify it passes**

Run: `php artisan test --filter=SalarySupersedeTest`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add app/Modules/Payroll routes/api/v1/payroll.php tests/Feature/Api/V1/Hr/SalarySupersedeTest.php
git commit -m "feat(payroll): supersede published statements with a new version"
```

---

### Task 3: Signed PDF payslip

**Files:**
- Modify: `composer.json`, `composer.lock` (via `composer require barryvdh/laravel-dompdf`)
- Create: `app/Modules/Payroll/Http/Controllers/SalaryStatementPdfController.php`
- Create: `resources/views/payroll/salary-statement.blade.php`
- Modify: `app/Modules/Payroll/Http/Controllers/EmployeeSalaryStatementController.php`
- Modify: `routes/api/v1/payroll.php`
- Test: `tests/Feature/Api/V1/App/SalaryStatementPdfTest.php`

**Interfaces:**
- Consumes: `EmployeeDirectory::findByUserId`, `SalaryStatement`, `SalaryStatementPresenter`.
- Produces: `GET /api/v1/salary-statements/{id}/pdf` → `{url, expires_at}`; `GET /api/v1/salary-statements/{id}/pdf/download` (signed) → PDF bytes.

- [ ] **Step 1: Write the failing feature test**

Tests:

```php
public function test_employee_gets_a_short_lived_signed_pdf_url_for_own_statement(): void
public function test_signed_url_returns_a_pdf_document(): void
public function test_employee_cannot_get_a_pdf_url_for_another_employees_statement(): void
public function test_tampered_signed_url_is_rejected(): void
```

For the download test, parse the returned URL with `parse_url` and call `$this->get($path.'?'.$query)`, then assert `200`, header `content-type` contains `application/pdf`, and the body starts with `%PDF`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=SalaryStatementPdfTest`
Expected: FAIL because the routes do not exist (404).

- [ ] **Step 3: Install the PDF renderer**

Run: `composer require barryvdh/laravel-dompdf`
Expected: `composer.json` and `composer.lock` updated; no app code changes required beyond the package discovery.

- [ ] **Step 4: Implement the URL endpoint**

Add `pdf(Request $request, int $id): ApiResponse` to `EmployeeSalaryStatementController`. Resolve the employee with `findByUserId`, load a `published` statement owned by that employee or throw `StatementNotFound`, then:

```php
$expiresAt = now()->addMinutes(10);
$url = URL::temporarySignedRoute('salary-statements.pdf.download', $expiresAt, ['id' => $statement->id]);

return ApiResponse::success([
    'url' => $url,
    'expires_at' => $expiresAt->toIso8601String(),
]);
```

- [ ] **Step 5: Implement the signed download controller and Blade view**

`SalaryStatementPdfController::download(int $id)` loads `period` and `components`, requires `published`, builds `$earnings`/`$deductions` from `components` ordered by `sort_order`, and returns:

```php
return Pdf::loadView('payroll.salary-statement', [
    'statement' => $statement,
    'period' => $statement->period,
    'employee' => $employee,
    'earnings' => $earnings,
    'deductions' => $deductions,
])->download('slip-gaji-'.$statement->period->period.'.pdf');
```

The Blade view renders: company header, employee name/number/division, period and pay date, earnings table, deductions table, total earnings, total deductions, net salary, publication date, and a footer stating the document was generated by HadirMetrik. Use only simple inline CSS supported by Dompdf (no flexbox/grid).

Routes:

```php
Route::get('salary-statements/{id}/pdf', [EmployeeSalaryStatementController::class, 'pdf'])->whereNumber('id');
Route::get('salary-statements/{id}/pdf/download', [SalaryStatementPdfController::class, 'download'])
    ->name('salary-statements.pdf.download')
    ->middleware('signed')
    ->whereNumber('id');
```

The download route must sit outside the `auth:sanctum` group and rely on the signature.

- [ ] **Step 6: Run test to verify it passes**

Run: `php artisan test --filter=SalaryStatementPdfTest`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add composer.json composer.lock app/Modules/Payroll resources/views/payroll routes/api/v1/payroll.php tests/Feature/Api/V1/App/SalaryStatementPdfTest.php
git commit -m "feat(payroll): serve payslips through signed PDF URLs"
```

---

### Task 4: Contract and roadmap documentation

**Files:**
- Modify: `docs/openapi/app.yaml`
- Modify: `docs/roadmap.md`

**Interfaces:**
- Consumes: endpoint shapes from Tasks 1–3.
- Produces: documented paths and updated Phase 7 status.

- [ ] **Step 1: Document the new endpoints**

Add to `docs/openapi/app.yaml`:
- `GET /api/v1/salary-statements/{id}/pdf` with `SalaryStatementPdfUrlResponse` (`data.url`, `data.expires_at`).
- `GET /api/v1/salary-statements/{id}/pdf/download` documented as a signed URL returning `application/pdf` (no bearer security).
- `POST /api/v1/hr/salary-statements/{id}/supersede` returning `SalaryStatementDetailResponse` with 409 on state conflict.
- `POST /api/v1/hr/salary-statements/{id}/publish` returning `SalaryStatementDetailResponse` with 409 on state conflict.
- Mention `late_penalty` and `absence` codes remain the documented component codes.

- [ ] **Step 2: Update the Phase 7 roadmap**

Replace the "Batas slice ini" bullets for late deductions, PDF, and supersede with completed descriptions, and leave the Flutter PDF/download integration as the remaining open item.

- [ ] **Step 3: Validate YAML**

Run: `php -r "yaml_parse_file('docs/openapi/app.yaml');"` or `ruby -e "require 'yaml'; YAML.load_file('docs/openapi/app.yaml')"`.
Expected: no parse error.

- [ ] **Step 4: Commit**

```bash
git add docs/openapi/app.yaml docs/roadmap.md
git commit -m "docs(payroll): document late deductions, PDF, and supersede"
```

---

### Task 5: Full verification

**Files:** none.

- [ ] **Step 1: Run the whole backend suite**

Run: `php artisan test`
Expected: all tests pass (currently 218; expect more).

- [ ] **Step 2: Run the targeted payroll suite**

Run: `php artisan test --filter=Payroll && php artisan test --filter=Salary`
Expected: PASS.

- [ ] **Step 3: Format only touched PHP files**

Run: `vendor/bin/pint --dirty`
Expected: only files changed on this branch are formatted; re-run tests afterward.

- [ ] **Step 4: Check the diff**

Run: `git diff --check && git status -sb`
Expected: no whitespace errors; only intended files changed.

- [ ] **Step 5: Commit any formatting fixes**

```bash
git add -A
git commit -m "style(payroll): format new payroll files"
```
