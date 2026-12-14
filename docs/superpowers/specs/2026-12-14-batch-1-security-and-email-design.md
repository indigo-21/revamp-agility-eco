# Batch 1: close the open API holes and stop duplicate or lost emails

Date: 2026-12-14
Status: awaiting approval
Repo: `revamp-agility-eco`, branch from `dev`. No change to `SurveyorsApp`.

## Why

- Anyone can request an inspector's one-time code and read it in the reply.
- Anyone can log any user out.
- `fetch-data` sends every user's password hash and code to any logged-in inspector. It reads each column straight off the model, so `$hidden` does not apply.
- Login and code endpoints have no rate limit, and `send-sms` costs money per call.
- Emails can be sent twice, and one failure stops the run. First and second notices are only selected on their exact due date, so a failed one is lost.

## Goals

- The holes above are closed.
- Installed app builds keep working.
- Each email is recorded once, retried on failure, and visible if it finally fails.

## Non-goals

- Raw SQL sync (batch 3).
- Server-enforced two-step login. The token is still issued before the code is entered.
- Limiting which rows `fetch-data` returns. It stays open to any logged-in inspector, apart from the three columns below.
- Allocation bug and race, `env()` cleanup elsewhere, slow query logging (batch 2).
- Changing when notices are due or their 00:00 UTC schedule.

## Approaches for email

| Option | Trade-off |
|---|---|
| A. Lock and mark rows | Small, but needs its own retry handling |
| **B. One queued job per email (chosen)** | New table and needs a worker; retries and duplicates handled |
| C. `withoutOverlapping()` only | Re-runs still duplicate and failures are still lost |

## Part 1: API

| Route | Access | Limit | Behaviour |
|---|---|---|---|
| `POST login-api` | public | 5/min per email+IP, 30/min per IP, 10/min per email | unchanged |
| `POST send-sms` | `auth:sanctum` | 3/min and 10/hour per user | user comes from token, body `id` ignored; reply has no code; provider errors are logged, not returned |
| `POST verify-otp` | `auth:sanctum` | 10/min per user | user from token; reply keeps the same keys (`otp` echoes the code just entered) |
| `POST logout-api` | public, reads bearer token | 30/min per IP | valid token: delete that user's tokens and clear verification, as today. Missing or stale token: return success and change nothing |
| `queue-status`, `queue-count`, `queue-progress` | `auth:sanctum` | 120/min per user | the web Jobs page uses its session |

Logout stays public so that a phone with a dead token can still log out locally.

**Code storage.** The hashed code goes in the cache (`otp:{userId}`, 10 minutes), not in `users.otp`. After 5 wrong tries the code is discarded and a new one must be sent. The attempt counter is an atomic increment, so parallel guesses cannot exceed the limit. A correct code is deleted on use. `users.otp` is set to null and no longer written; `otp_verified_at` is still written. This needs no `users` migration, which matters because new columns there would be synced to the app.

**Effect on users.** Someone who reinstalls or re-logs in without logging out is asked for a new code.

**Sync.** For `users`, `fetch-data` keeps the same keys but sends `password` as `""` (the app's column is `NOT NULL`), and `remember_token` and `otp` as `null`. The app does not use the synced values.

## Part 2: email

### Table `email_dispatches`

`id`, `job_id` (FK), `kind` (`result_failed`, `result_passed`, `first_notice`, `second_notice`), `dedupe_key` (unique), `status` (`pending`, `sending`, `sent`, `failed`), `attempts`, `claimed_at`, `sent_at`, `last_error`, timestamps. Index `(status, updated_at)`.

Also add index `(is_sent, id)` to `queued_sms`. Both migrations can be rolled back.

Dedupe keys:
- Result emails: `{kind}:{job_id}:{queued_sms.created_at}`. A replayed app insert carries the same timestamp and collapses; a later re-inspection does not.
- Notices: `{kind}:{job_id}`.

### Flow

1. The scheduled command picks candidates with `chunkById(200)`, inserts with `insertOrIgnore`, and dispatches a job after commit for each new row. For result emails, `queued_sms.is_sent = 1` is set in the same transaction and now means "handed off".
2. `SendDispatchedEmail` claims its row with a conditional update (`pending` to `sending`; a `sending` claim older than 10 minutes can be taken over), loads the job with its relations, sends, and marks `sent`.
3. Retries: 5 tries, backoff 1, 5, 15, 60 minutes, job timeout 60s (under `retry_after` of 90). After the last one the row is `failed`, with `last_error`, and a log line.
4. A sweep in the same command re-dispatches `pending` rows older than 15 minutes (and stale `sending` ones), covering a crash between commit and dispatch.

All three commands run with `withoutOverlapping()->onOneServer()`. The notice commands use `whereDoesntHave('remediation')` and eager loading.

Delivery is at least once: a crash after Postmark accepts and before the row is marked can still send twice.

### Rules

- Result row whose job is not status 16 or 3: stays pending; after 30 days it is marked handed off and logged.
- Missing template: the row stays pending, as today.
- Missing installer, client or other required data: that dispatch fails and is logged; the others carry on.
- Recipients, subjects, bodies and BCC are unchanged.
- A notice whose job gets a remediation before the send (for example during retries) is not sent; the dispatch is marked `sent` with `last_error = 'skipped: remediation logged'`.
- A `queued_sms` row with no `created_at` uses its `id` in the dedupe key.

### First deploy

Old `is_sent = 0` rows may be sitting in production, so switching on could send stale emails. The migration marks unsent rows older than 7 days as handed off and logs the count. Count them before deploying.

## Logging

Each dispatch and auth failure logs user or job id, kind and attempt. No codes, tokens, passwords or email addresses. `email_dispatches` is the send audit trail.

## Testing

**Do this first.** `phpunit.xml` has its test database commented out, so tests use the `.env` MySQL database, and the existing Breeze tests use `RefreshDatabase`, which wipes it. Point `phpunit.xml` at a separate `agility_eco_test` database before running anything.

- Code endpoints need a token, ignore a spoofed `id`, never return a new code, expire, and lock after 5 tries.
- Logout with no, stale and valid token.
- Each limit returns 429.
- `fetch-data` users rows hold no hash or code.
- Running a command twice creates one dispatch and one email.
- A job run twice sends once.
- A mail failure retries and does not block other rows.

## Deploy checks

1. A queue worker processes the `default` queue. Job allocation uses named queues, so a worker limited to those would leave email unsent.
2. The scheduler runs.
3. `APP_URL` (or `SANCTUM_STATEFUL_DOMAINS`) matches the web domain, or the Jobs page progress bar gets 401.
4. Count of unsent `queued_sms` rows.

## My calls, check these

- Rate limit numbers, 10 minute expiry, 5 tries.
- 30 day and 7 day cut-offs for unsent rows.
- Email goes on the `default` queue.
- New and touched code uses `config()` instead of `env()`.
