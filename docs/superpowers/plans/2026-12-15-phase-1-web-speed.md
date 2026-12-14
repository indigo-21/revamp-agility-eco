# Phase 1 Web Speed Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Fix the two broken pages and the slow ones without changing how people work.

**Architecture:** Big lists become server-side DataTables (yajra, already installed) served by the same controller URL on AJAX requests. CSV export asks the server for all filtered rows, then uses the same client-side export as today. Manage Jobs looks booked dates up once per batch of rows.

**Tech Stack:** Laravel 12, yajra/laravel-datatables 12, jQuery DataTables + Buttons, PHPUnit 11 (MySQL test DB on 127.0.0.1:3399).

**Spec:** docs/superpowers/specs/2026-12-15-phase-1-web-speed-design.md

## Global Constraints

- Same columns, filters, buttons, permissions, search, sorting, 10 rows per page, CSV of all filtered rows.
- No new Composer or npm packages; deploy stays `git pull` plus artisan commands.
- Query count of a list request must not grow with row count.

## Review Focus

- CSV export of a converted list after searching: every matching row, not just the visible 10.
- Invoice button on page 2 or after a search still works.
- Soft-deleted inspector, client or user behind a row: page shows it, no error.
- Non-admin Manage Jobs CSV export still returns only the current page.
- Job numbers with no group suffix show "N/A" for booked date.

---

### Task 1: Server-side lists

**Files:** Modify `AccountReconciliationController`, `BookingExceptionController`, `RemoveJobExceptionController` and their index views; `public/assets/js/account-reconciliation.js`. Create `public/assets/js/global/server-table.js`. Test `tests/Feature/Web/ServerListTest.php`, `tests/Support/GrantsNavigation.php`.

**Interfaces:** Produces `serverTable(selector, columns)` (JS) and `grant(User $user, string $link, int $permission = 3): void`.

- [ ] Failing tests: AJAX GET returns `recordsTotal` = all matching jobs and `data` of at most `length`; filters `invoice_status_id` / `client_name`; search by job number, inspector name, address, status description; `order` on a related column; `length=-1` returns all; query count equal for 2 and 8 rows; HTML page contains no job rows and shows the job count.
- [ ] Implement: `DataTables::eloquent($query->with(...))->filterColumn(...)->orderColumn(...)->only([...])->toJson()` when `$request->ajax()`. Action button rendered in JS only when `$userPermission >= 2`, bound with `$(document).on('click', '.invoiceBtn', ...)`.
- [ ] Run tests, commit.

### Task 2: Property Inspector and Document Exception

**Files:** Modify `PropertyInspectorExceptionController`, views `exception/property-inspector/index` and `exception/document/index`. Test `tests/Feature/Web/ExceptionPagesTest.php`.

- [ ] Failing tests: Document Exception with a soft-deleted inspector user and soft-deleted inspector returns 200 and shows "N/A"; Property Inspector Exception query count equal for 2 and 8 groups.
- [ ] Implement: null-safe template access; `with(['jobStatus','client.user','property'])`.
- [ ] Run tests, commit.

### Task 3: Manage Jobs, export libraries, login image, asset versions

**Files:** Create `app/Support/BookedDates.php`, `app/Support/Asset.php`. Modify `JobsDataTable`, `JobController@exportCsv`, `includes/datatables-scripts.blade.php`, reminder-exception and client-configuration views, views referencing `assets/js|css`, `layouts/guest.blade.php`, `public/assets/images/login-bg.jpg`. Test `tests/Feature/Web/JobListTest.php`, `tests/Feature/Web/PageAssetsTest.php`.

**Interfaces:** `BookedDates::attach(Collection $jobs): Collection` sets `latest_booked_date` (null when none); `Asset::url(string $path): string`.

- [ ] Failing tests: booked date is the newest `Booked` booking of the job group (other outcomes ignored); at most one bookings query for 2 or 8 rows, table and CSV; postcode/status column search still works; ordinary list page has no `pdfmake`, the two export pages do; own script URLs carry `?v=`; login image under 400 KB and 1920 px wide.
- [ ] Implement: `$query->afterQuery(fn ($jobs) => BookedDates::attach($jobs))`; remove both duplicate definitions; `@include(..., ['withExportLibs' => true])`; `sips --resampleWidth 1920 -s formatOptions 70`.
- [ ] Run tests, commit.

### Task 4: Server settings guide

**Files:** Create `docs/deploy/phase-1-server-settings.md`: compression, static caching, HTTP/2, OPcache, Laravel caches; each with check and undo.

- [ ] Write, commit.

## Done

- `php artisan test` new and earlier suites pass; only the known old Breeze/example failures remain.
- Converted pages tried in a browser against local test data: paging, search, CSV, Invoice.
