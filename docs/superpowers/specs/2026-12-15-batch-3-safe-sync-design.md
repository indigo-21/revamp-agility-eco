# Batch 3: stop running SQL sent by the mobile app

## Why

`/api/store-query` stores whatever text the app sends, and `app:store-sync-logs-command` runs it with `DB::statement`. Any inspector login can run any SQL. The server is deployed before any new app build, so installed phones must keep working.

## Approaches

- **A, server only (chosen):** same endpoint, accept only the app's own statements and apply them as data. No app release. The server still reads SQL text, so a changed app statement needs a server change.
- **B, structured endpoint and new app:** clean, but the hole stays open until every phone updates.
- **C, A now and B later:** B remains possible; it is not part of this batch.

## What is accepted

Matched on shape (whitespace ignored), with values read using SQLite quoting (`''` is the only escape) and always bound as parameters.

| Statement | Allowed only when |
|---|---|
| `INSERT INTO bookings` | `user_id` and `property_inspector_id` are the sender's, and the job is theirs |
| `UPDATE jobs ... WHERE job_number LIKE` (booking, rebook, no-show, close; with or without `AND job_status_id IN (1, 2, 25)`) | the sender has a job in that group. The app sends the group number (`AES0000000001` covers `-01`, `-02`); the change reaches the sender's open jobs in it |
| `UPDATE jobs ... WHERE id LIKE` (survey completed) | the job is theirs |
| `INSERT INTO completed_jobs` | the job is theirs |
| `INSERT INTO completed_job_photos`, `UPDATE completed_job_photos SET status` | the photo's survey belongs to their job |
| `INSERT INTO queued_sms` | the job is theirs, and `is_sent` is 0 |

Status and invoice values are limited to the ones the app can send. The old job statements without the status condition are applied with it.

## What happens to each request

- Applied immediately, in one transaction. The scheduled command and its schedule entry are removed.
- **Applied or repeat:** 200, so the phone deletes its copy. A repeat is the same text from the same user within 24 hours, checked under a per-user lock.
- **Unrecognised, not allowed, or not their job:** kept on the server as `held` with the reason, logged to the `security` channel without the SQL, and answered 200. Nothing is run and nothing is lost.
- **Database error:** 500 and nothing recorded, so the phone retries.

## Storage and other endpoints

- Migration on `temp_sync_logs`: add nullable `user_id`, `hash` (indexed), `status`, `reason`; mark existing rows `held`.
- Applied rows keep the hash and lose the SQL text (it contains personal data); they are deleted after 30 days. Held rows stay.
- `/api/fetch-data` returns `[]` for `temp_sync_logs`. Today every phone downloads all pending statements and sends them again.

## Testing

Each accepted statement, built exactly as the app builds it; another inspector's job; injected or extra SQL; a comment with quotes and backslashes stored as typed; a repeat request; a database error; `fetch-data` returning nothing for the sync table.

## Deploy

Let the current command empty `temp_sync_logs` before pulling, then `php artisan migrate --force` and restart workers. Check held rows the next day.

## Not in this batch

A new app build; `fetch-data` trusting the `property_inspector_id` it is given; app timestamps (`BookingService.js` sets "today" once when the app starts, so booking and close dates can be wrong).
