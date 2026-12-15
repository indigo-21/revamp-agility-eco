# Phase 2 data speed Implementation Plan

**Goal:** per the spec. **Spec:** docs/superpowers/specs/2026-12-16-phase-2-data-speed-design.md
**Stack:** Laravel 12, MySQL 8 (tests, Docker :3399), PHPUnit.

## Global Constraints
- Output of every list/export identical to today; app 2.4.0 payload unchanged.
- TDD: each task test first, watch it fail.

## Tasks
1. **Column + migration + fetch-data guard.** Test: `tests/Feature/Database/BookingKeyTest.php` (key derived on insert for jobs `AES0000017758-02`, `0000006711-01`, bookings `AES0000017758`; equal across them where expected) and extend `CurrentAppContractTest` so `jobs`/`bookings` payload has no `booking_key`. Files: new migration, `DataSyncController` (hide column).
2. **Booked Date via key.** Test: `BookedDatesTest` (latest Booked booking per job, other outcomes ignored, odd `0000006711` jobs match, no booking = N/A) plus query-count test on `BookedDates::attach`. Rewrite `BookedDates::attach`, `JobsDataTable`/`UpdateSurveyDataTable` order + per-row lookup, `ReminderExceptionsDataTable`, `JobController::exportCsv`/show, `OpenNcController` lookup.
3. **Dashboard + billing.** Test: dashboard counts equal before/after on seeded jobs, one query for counts; billing report counts. Change `DashboardController`, `BillingReportCommand`.
4. **Indexes.** Load local data into the test DB copy, `EXPLAIN` before/after, keep only wins; one guarded migration with `down()`.
5. Full suite, whole-branch review, merge to `dev`.
