# Batch 2: safe job allocation, `env()` cleanup and logging

Date: 2026-12-14
Status: awaiting approval
Repo: `revamp-agility-eco`, branch from `dev`. No app change.

## Why

- The unbooked-job count checks `$job->status`, a column that does not exist, so it is always 0.
- When every candidate fails a filter (job type, measure, rating, availability), the pool is left unchanged. Someone full or unqualified is allocated anyway.
- Two workers can read the same last job number (the save then fails) or fill one inspector past capacity.
- Nothing is in a transaction. A failure part-way leaves a job without customer, property or measure, and the retry creates another.
- The allocation job may run 300s while the queue hands it out again after 90s by default.
- `env()` is used outside config files, so those values are null once config is cached.
- One log file that grows forever, no slow query log, no request id.

## Goals

- Allocation is correct with several workers and web requests at once.
- A failed allocation leaves nothing behind.
- Slow queries and errors can be found and traced to a request and user.

## Non-goals

- Changing the order of allocation preferences, or the capacity formula (it subtracts one per unbooked job, not hours).
- The client/installer filter, which is switched off.
- Making allocation run in parallel.
- Idempotency if a worker dies after committing but before removing the queue job. The rerun records a duplicate (status 6), as a re-upload does today.
- Booked Date and export query rewrites, indexes (batch 4).

## Approaches

| Option | Trade-off |
|---|---|
| **A. One allocation lock and transaction (chosen)** | Fixes both races simply; rows are allocated one at a time |
| B. Lock per inspector plus a job number counter | Parallel, more code, deadlock risk |
| C. Single allocation worker | No code; breaks when a worker is added, and web requests bypass it |

## Part 1: allocation

**Lock.** `JobService::store` and `update` run inside `Cache::lock('job-allocation', 60)->block(30)`, then `DB::transaction(..., 3)`. The lock is released after the commit. One `store` call is one transaction, so all its measures save or none do. This covers the queue, the small-upload and manual web paths, and data validation exceptions.

**If the lock cannot be had in 30s:** a queue job fails and retries; a web request shows "Allocation is busy, try again". A small upload keeps the rows already saved and reports how many.

**Queue job.** `$timeout` drops from 300 to 60, below `retry_after`, with backoff `[10, 30, 60]`.

**Filters.** An empty result at job type, measure, availability or rating means no inspector: the job is saved with status 22. The employment preference step keeps its current fallback. The existing-certificate shortcut (same inspector for the same property) is unchanged.

**Unbooked count.** Counts the inspector's jobs with `job_status_id = 25`.

**Speed inside the lock.** Candidates are loaded once with postcodes, job types, measures and user eager loaded, and job counts from `withCount`, instead of loading every job of every inspector.

**Effect to expect.** More jobs will be left unallocated (status 22). Today's numbers hide that inspectors are full or not qualified.

## Part 2: `env()`

Every `env()` outside `config/` moves to config: `app.url`, `app.name`, `app.employer`, `app.force_https`, `mail.employer_address`. That includes the Blade views. The QR code address loses its double slash. A test fails if `env(` reappears under `app/`, `routes/` or `resources/`.

## Part 3: logging

| Item | Behaviour |
|---|---|
| Main log | `daily`, 30 days (production needs `LOG_STACK=daily`) |
| `slow_queries` channel | queries over 500 ms: SQL, duration, route, user id, request id. **No bindings**, they can hold personal data |
| Slow request | warning when a request spends over 2000 ms in the database |
| Request id | middleware adds `request_id` to every log line and an `X-Request-Id` response header |
| Exceptions | user id, route and request id added as context |
| `jobs` channel | queue job failures and scheduled command failures |
| `security` channel | failed logins, rejected codes, rate limit hits; ids and IP only |
| Lazy loading | violations are logged, never thrown |
| Export | stops logging the whole request |

Levels and thresholds are config values.

## Testing

- Two allocations at once: the second waits for the lock; job numbers differ.
- A failure while saving the property leaves no job, customer or measure.
- Full or unqualified pool gives status 22; a qualified, free inspector gives 25.
- Status 25 jobs reduce capacity.
- Query count for allocation does not grow with the number of past jobs.
- Lock timeout: the queue job throws; the web request shows the message.
- No `env(` outside config.
- Slow query is logged without bindings; request id appears in logs and header.

## Deploy

`composer install` not needed. No migration. Set `LOG_STACK=daily`, rebuild the config cache, restart workers.

## My calls, check these

- 60s lock, 30s wait, 500 ms and 2000 ms thresholds, 30 days of logs.
- The in-process "prefer a different inspector than last time" rule stays; it only affects fairness.
