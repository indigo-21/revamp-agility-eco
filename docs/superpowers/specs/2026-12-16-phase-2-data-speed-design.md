# Phase 2: data speed (design)

Approved by the user on 2026-12-16 (chat: "Yes, approve it").

## Goal
Make Booked Date (sort, search, export, per-row lookups), the dashboard and the billing report fast on large tables, with no change to what users see, to uploads, or to what the deployed app 2.4.0 receives.

## Decisions
- New generated, indexed column `booking_key` on `jobs` and `bookings` (not `job_group`, which `ManageBookings` and `ReminderExceptions` already use as a SELECT alias for the full group). Value: the job number without its `-NN` suffix, last 10 characters. Computed by the database on every insert/update, so uploads and app sync need no code change and no backfill.
- A job matches a booking when their `booking_key` is equal. Checked on local near-production data: identical to today's "contains" rule for all 13,258 groups (incl. the 6 `0000006711-0N` jobs).
- `/api/fetch-data` must not send `booking_key` (the 2.4.0 app inserts every column it receives). A contract test pins the column list for `jobs` and `bookings`.
- Migration works on MySQL 8 and MariaDB 10.4. Virtual generated column plus index, rollback drops both.
- Indexes only where `EXPLAIN` shows a win on realistic data. Searches stay "contains" (no prefix change).
- Dashboard: five COUNTs become one query, no cache. Billing report: `count()` instead of loading users.
- Lazy loading guard already exists (batch 2): no work.

## Non-goals
No change to search semantics, screens, upload flow or app. No cache (waits for Redis).

## Risks and checks
- Sync columns (above). Rows with job number shorter than 4 characters get key of the whole number (same as no match today).
- Before release: user runs a read-only comparison query on production; staging MySQL version confirmed.
