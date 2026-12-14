# Batch 2: Safe Allocation, Config and Logging Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make job allocation correct under concurrency, stop `env()` use outside config, and add traceable logging.

**Architecture:** `JobService` takes one cache lock and one transaction around numbering, choosing and saving. Logging is wired through one service provider and one middleware.

**Tech Stack:** Laravel 12, PHP 8.3, MySQL 8, database queue and cache, PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-12-14-batch-2-allocation-and-logging-design.md`

## Global Constraints

- Branch `fix/batch-2-allocation-logging` from `dev`. Commit per task. Do not push.
- Tests only against the disposable `agility-test-db` container (port 3399). Run them with `--filter='Tests\\Feature\\(Api|Email|Allocation|Logging|Config|TestDatabaseGuard|TestSchema)'`; the old Breeze tests fail on `dev` for schema reasons.
- Lock `job-allocation`: 60s hold, 30s wait. Transaction attempts 3. Job `$timeout = 60`, backoff `[10, 30, 60]`.
- Slow query 500 ms; slow request 2000 ms of database time; daily logs 30 days.
- Logs never carry query bindings, request bodies, codes, tokens, passwords, email addresses or phone numbers.
- Allocation preference order and the capacity formula do not change.
- No migration, no new Composer package.

## Review Focus

1. A CSV row with a measure category that does not exist: saved with status 8, no error from the filters (Task 1).
2. An inspector with no `hours_spent`: treated as no capacity, not a crash (Task 1).
3. A small upload that hits a busy lock on row 3: rows 1 and 2 stay, the message says 2 were imported (Task 3).
4. A cache-configured app: every former `env()` value still resolves (Task 4).
5. A slow query that runs from the queue, with no request or user: logged without error (Task 5).

---

### Task 1: Filters that can say "nobody"

**Files:**
- Modify: `app/Services/PropertyInspectorJobAllocationService.php`
- Create: `tests/Support/BuildsAllocation.php`, `tests/Feature/Allocation/InspectorSelectionTest.php`

**Interfaces:**
- `PIAllocationProcess($request, $measure, $notFirmAvailable = false): ?Collection`, returning `null` when nobody qualifies.
- Trait `BuildsAllocation` (uses `BuildsDomain`): `makeAllocatableInspector(array $overrides = []): PropertyInspector` (postcode `AB`, one job type, one measure, `hours_spent` 8, works weekends) and `makeAllocationRequest(array $overrides = []): object` with a matching client (active key details, SLA 28 days), installer, scheme, measure, valid UK phone, and `measures` as an array of `['job_suffix','umr','measure_cat','info']`.

- [ ] **Step 1: Failing tests** (each calls `(new JobService)->store($request)` and reads the saved job):

| Test | Expected `job_status_id` / inspector |
|---|---|
| `test_qualified_free_inspector_is_allocated` | 25, that inspector |
| `test_wrong_job_type_leaves_job_unallocated` | 22, null |
| `test_wrong_measure_leaves_job_unallocated` | 22, null |
| `test_full_inspector_leaves_job_unallocated` (`hours_spent` 1, more status-25 jobs than available days) | 22, null |
| `test_unbooked_jobs_reduce_capacity` | the free inspector of two, not the loaded one |
| `test_inspector_without_hours_is_not_allocated` | 22 |
| `test_unknown_measure_category_is_status_8` | 8 |
| `test_query_count_does_not_grow_with_job_history` | same count with 1 and 20 past jobs per inspector, under `Model::preventLazyLoading()` |

- [ ] **Step 2:** Run `php artisan test --filter=InspectorSelectionTest`. Expected: the wrong-type, wrong-measure, full, unbooked and query-count tests FAIL.
- [ ] **Step 3:** Implement. Job type, measure, availability and rating filters assign the empty pool; `PIAllocationProcess` returns `null` as soon as the pool is empty. `employeePreferenceLogic` keeps its fallback. Load candidates once with `propertyInspectorPostcodes.outwardPostcode`, `propertyInspectorJobTypes`, `propertyInspectorMeasures`, `user`, `withCount(['job', 'job as unbooked_count' => status 25])`. Resolve client and measure once, outside the per-inspector loop.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: only allocate inspectors who qualify and have room`.

### Task 2: One lock, one transaction

**Files:**
- Modify: `app/Services/JobService.php`
- Create: `config/allocation.php` (`lock_seconds` 60, `lock_wait_seconds` 30), `app/Exceptions/AllocationBusy.php`, `tests/Feature/Allocation/AllocationLockTest.php`

**Interfaces:**
- `private function exclusively(Closure $work): mixed`: `Cache::lock('job-allocation', …)->block(…)`, then `DB::transaction($work, 3)`; turns `LockTimeoutException` into `AllocationBusy`.
- `store($request)` and `update($request, $measure)` keep signatures and return values.

- [ ] **Step 1: Failing tests:**
  - `test_store_waits_for_the_lock`: hold `Cache::lock('job-allocation', 60)->get()`, set wait 0, expect `AllocationBusy` and no `jobs` row. Same for `update`.
  - `test_failure_part_way_saves_nothing`: a `Property::creating` listener throws; `jobs`, `customers`, `properties`, `job_measures` all empty.
  - `test_two_measures_save_together`: the second throws; nothing saved.
  - `test_lock_is_released_after_success_and_failure`: the lock can be taken afterwards.
  - `test_job_numbers_differ`: two stores give two different `job_number`s.
- [ ] **Step 2:** Run `php artisan test --filter=AllocationLockTest`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Rerun with `--filter=Allocation`. Expected: PASS.
- [ ] **Step 5: Commit** `fix: serialise allocation and save atomically`.

### Task 3: Queue job and web behaviour when busy

**Files:**
- Modify: `app/Jobs/JobAllocationProcess.php`, `app/Http/Controllers/JobController.php`, `app/Http/Controllers/DataValidationExceptionController.php`
- Test: `tests/Feature/Allocation/BusyAllocationTest.php`

**Interfaces:** Consumes `AllocationBusy`. Message: `Allocation is busy, try again.`

- [ ] **Step 1: Failing tests:**
  - job has `timeout` 60, `backoff()` `[10, 30, 60]`, and `handle()` throws `AllocationBusy` when the lock is held
  - `JobController@store` returns 423 with the message
  - `upload` of 3 rows where the third is busy redirects with `Imported 2 of 3 jobs. Allocation is busy, try again.`
- [ ] **Step 2:** Run `php artisan test --filter=BusyAllocationTest`. Expected: FAIL.
- [ ] **Step 3:** Implement. Call the controllers through `app()->call` in tests if their routes need navigation permissions.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: handle a busy allocator`.

### Task 4: No `env()` outside config

**Files:**
- Modify: `config/app.php` (`employer`, `force_https`), `app/Providers/AppServiceProvider.php`, `ReminderExceptionController`, `CompletedJobController`, `PropertyInspectorController`, `SicknessHolidayController`, `RemediationService`, `UserService`, `ResetPasswordNotification`, and the views `installer-portal/show`, `remediation-review/show`, `property-inspector/stepper/photo-and-id`, `stepper/job-skills`
- Test: `tests/Feature/Config/NoEnvOutsideConfigTest.php`

- [ ] **Step 1: Failing tests:** `test_env_is_only_read_in_config` scans `app/`, `routes/`, `resources/views/` for `env(` (ignoring `getenv`) and asserts none, listing offenders; `test_qr_url_has_one_trailing_slash` with `config(['app.url' => 'https://x.test/'])`.
- [ ] **Step 2:** Run `php artisan test --filter=NoEnvOutsideConfig`. Expected: FAIL listing the files.
- [ ] **Step 3:** Replace with `config()`. Delete commented-out `env(` lines too.
- [ ] **Step 4:** Rerun. Expected: PASS. Then `php artisan view:cache && php artisan view:clear`. Expected: no error.
- [ ] **Step 5: Commit** `fix: read settings through config`.

### Task 5: Logging

**Files:**
- Create: `app/Providers/LoggingServiceProvider.php`, `app/Http/Middleware/AssignRequestId.php`, `config/observability.php`, `tests/Feature/Logging/LoggingTest.php`
- Modify: `config/logging.php` (channels `slow_queries`, `jobs`, `security`, all daily; `daily.days` default 30), `bootstrap/providers.php`, `bootstrap/app.php`, `routes/console.php`, `AuthController`, `SMSSendController`, `LoginRequest`, `JobController` (remove the export params log), `.env.example` (`LOG_STACK=daily`)

**Interfaces:**
- `config/observability.php`: `slow_query_ms` 500, `slow_request_db_ms` 2000.
- Header `X-Request-Id` (a UUID; an incoming value is kept only if it is a UUID).

- [ ] **Step 1: Failing tests** (spy on the channel):

| Test | Assertion |
|---|---|
| `test_response_carries_request_id` | header is a UUID; a junk incoming value is replaced |
| `test_slow_query_is_logged_without_bindings` | threshold 0; context has `sql`, `ms`, no `bindings`, and the bound value appears nowhere |
| `test_slow_query_outside_a_request` | logs with null route and user |
| `test_failed_login_and_code_go_to_security` | context holds ids and IP, no email or code |
| `test_throttled_request_goes_to_security` | a 429 logs once |
| `test_failed_queue_job_goes_to_jobs` | job class and exception class |
| `test_lazy_load_is_logged_not_thrown` | no exception, one warning |
| `test_export_does_not_log_the_request` | the old message is absent from `JobController` |

- [ ] **Step 2:** Run `php artisan test --filter=LoggingTest`. Expected: FAIL.
- [ ] **Step 3:** Implement: `DB::listen`, `DB::whenQueryingForLongerThan`, `Queue::failing`, `onFailure` on each scheduled command, `Model::preventLazyLoading()` with `handleLazyLoadingViolationUsing`, `withExceptions()->context()`.
- [ ] **Step 4:** Run the Global Constraints filter. Expected: all PASS.
- [ ] **Step 5: Commit** `feat: request ids, slow query and security logs`.

## Before deploying (needs production access)

1. Set `LOG_STACK=daily`.
2. `php artisan config:cache`, then restart the queue workers.
3. Expect more status 22 jobs; tell whoever reassigns them.
