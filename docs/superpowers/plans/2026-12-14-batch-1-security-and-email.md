# Batch 1: API Security and Reliable Email Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Close the open API holes and make remediation emails send once, with retries.

**Architecture:** Endpoint fixes stay compatible with installed app builds. Each email becomes a row in `email_dispatches` with a unique key, sent by one queued job; scheduled commands only record and dispatch.

**Tech Stack:** Laravel 12, PHP 8.3, Sanctum, database queue and cache, PHPUnit 11, MySQL 8.

**Spec:** `docs/superpowers/specs/2026-12-14-batch-1-security-and-email-design.md`

## Global Constraints

- Branch `fix/batch-1-security-email` from `dev`. Commit per task. Do not push.
- No change to `SurveyorsApp`. Existing response keys stay.
- Limits: login 5/min per email+IP and 30/min per IP; send-sms 3/min and 10/hour per user; verify-otp 10/min per user; logout 30/min per IP; queue routes 120/min per user.
- Code: 6 digits, 600 s lifetime, discarded after 5 wrong tries.
- Job: `$tries = 5`, `$timeout = 60`, backoff `[60, 300, 900, 3600]`, `default` queue.
- Stale `sending` claim: 10 min. Sweep age: 15 min. Cut-offs: 30 days (wrong status), 7 days (first deploy).
- Recipients, subjects, bodies and BCC unchanged.
- New and touched code uses `config()`, never `env()`.
- Logs carry ids, kind and attempt. Never codes, tokens, passwords or email addresses.
- **Never run tests against the `.env` database** (`agility_eco_production`, local). Existing Breeze tests use `RefreshDatabase`. Task 1 comes first. Run only the new tests (`--filter`); the Breeze tests use a factory with a `name` column this schema lacks.

## Review Focus

1. A `queued_sms` row whose job is soft-deleted or missing: it is marked handled and the other rows continue (Task 7).
2. An inspector taps Resend: the new code works and the old one does not (Task 3).
3. Logout with `Authorization: Bearer null`, which the app sends when it has no token: 200 (Task 4).
4. The web Jobs page polls `queue-status` with a session and `Referer`: 200 (Task 5).
5. An installer with a blank email address: that dispatch is `failed`, others send (Task 6).

---

### Task 1: Isolated test database

**Files:**
- Modify: `phpunit.xml`, `tests/TestCase.php`
- Create: `tests/Support/BuildsDomain.php`, `tests/Feature/TestDatabaseGuardTest.php`

**Interfaces:**
- Produces: `TestCase::assertTestDatabase(string $name): void` (static; throws `RuntimeException` unless `$name` ends in `_test`), called from an overridden `setUpTraits()` **before** `parent::setUpTraits()`, so it runs before any wipe.
- Produces trait `Tests\Support\BuildsDomain`, inserting with `DB::table` (no factories):
  - `makeUser(array $attrs = []): App\Models\User`
  - `makeInspector(array $userAttrs = []): App\Models\User` (`user_type_id` 4, active `property_inspectors` row)
  - `makeJob(int $statusId, ?string $remediationType = 'NC', array $overrides = []): App\Models\Job` with client, installer (each with a user), property and measure
  - `makeTemplate(int $dataId, ?string $remediationType = null): App\Models\MessageTemplate`
  - `completeJob(Job $job, Carbon $at): void`; `logRemediation(Job $job): void`
  - `queueResultRow(Job $job, ?Carbon $at = null): int` (inserts `queued_sms`)

- [ ] **Step 1:** Create the branch: `git checkout -b fix/batch-1-security-email`.
- [ ] **Step 2:** Start a throwaway database, separate from every existing one:

```bash
docker run -d --name agility-test-db -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=agility_eco_test -p 127.0.0.1:3399:3306 mysql:8
```

- [ ] **Step 3:** In `phpunit.xml` set, each with `force="true"`: `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3399`, `DB_DATABASE=agility_eco_test`, `DB_USERNAME=root`, `DB_PASSWORD=test`, `DB_URL=` (empty), `APP_URL=http://localhost`. Remove the two commented sqlite lines.
- [ ] **Step 4: Write the failing test** in `TestDatabaseGuardTest`:

```php
public function test_guard_rejects_a_non_test_database(): void
{
    $this->expectException(\RuntimeException::class);
    TestCase::assertTestDatabase('agility_eco_production');
}

public function test_suite_runs_on_the_test_database(): void
{
    $this->assertSame('agility_eco_test', DB::connection()->getDatabaseName());
}
```

- [ ] **Step 5:** Run `php artisan test --filter=TestDatabaseGuardTest`. Expected: FAIL, `assertTestDatabase` undefined.
- [ ] **Step 6:** Implement the guard and the trait. Rerun. Expected: PASS.
- [ ] **Step 7:** Add `test_schema_migrates_and_helpers_build_a_job` (uses `RefreshDatabase`), asserting `makeJob(16)->installer->user->email` is non-empty. Run the filter again. Expected: PASS. If a migration fails on the empty database, stop and report it. Never run `migrate:fresh` by hand; it can read `.env`.
- [ ] **Step 8: Commit** `test: isolate the test database`.

### Task 2: Remove secrets from data sync

**Files:**
- Modify: `app/Http/Controllers/api/DataSyncController.php`
- Test: `tests/Feature/Api/FetchDataRedactionTest.php`

**Interfaces:** Produces `private function redact(string $table, array $row): array`, applied in both the `limit` path and the streamed path.

- [ ] **Step 1: Failing tests** `test_streamed_users_have_no_secrets` and `test_limited_users_have_no_secrets` (body `table=users`, the second with `limit=10`; `Sanctum::actingAs` an inspector; decode `streamedContent()` for the first):

```php
foreach ($rows as $row) {
    $this->assertSame('', $row['password']);
    $this->assertNull($row['remember_token']);
    $this->assertNull($row['otp']);
    $this->assertNotEmpty($row['email']);
}
```

- [ ] **Step 2:** Run `php artisan test --filter=FetchDataRedaction`. Expected: FAIL, password is a hash.
- [ ] **Step 3:** Implement `redact`: only for `users`, keys stay present.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: stop syncing password hashes and codes`.

### Task 3: Authenticated, expiring one-time codes

**Files:**
- Create: `app/Services/OtpService.php`, `app/Http/Requests/VerifyOtpRequest.php`
- Modify: `app/Http/Controllers/SMSSendController.php`, `routes/api.php` (move `send-sms` and `verify-otp` inside `auth:sanctum`)
- Test: `tests/Feature/Api/OtpTest.php`

**Interfaces:**
- Produces: `OtpService::issue(int $userId): string`, `verify(int $userId, string $code): bool`, `forget(int $userId): void`.
- Cache keys `otp:{userId}` (hashed code) and `otp-attempts:{userId}`; count attempts with `Cache::add` then `Cache::increment` (atomic). `issue` resets attempts; a correct code is forgotten.

- [ ] **Step 1: Failing tests** (mock `VonageSmsService`, read the code from the message argument):

| Test | Assertion |
|---|---|
| `test_send_and_verify_need_a_token` | both 401 without one |
| `test_send_uses_token_user_and_returns_no_code` | posting another user's `id` texts the token user's mobile; `assertJsonMissingPath('otp')`; `users.otp` is null |
| `test_correct_code_verifies_once` | 200, keys `status,otp_verified_at,otp,message`; `otp` equals the code; same code again 422 |
| `test_code_expires` | `travel(601)->seconds()` then 422 |
| `test_five_wrong_tries_discard_the_code` | 5 × 422, then the correct code 422 |
| `test_resend_replaces_the_code` | old code 422, new code 200 |
| `test_provider_failure_hides_details` | mock throws `Exception('secret')`; 500, message `Failed to send SMS.` |

Wrong-code message stays `Invalid OTP, please try again.`; `VerifyOtpRequest` rules: `otp` => `required|digits:6`.

- [ ] **Step 2:** Run `php artisan test --filter=OtpTest`. Expected: FAIL.
- [ ] **Step 3:** Implement. Controller uses `$request->user()`; set `users.otp = null` on send and `otp_verified_at = now()` on a correct code; log failures with `user_id` and exception class only.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: require a token for one-time codes`.

### Task 4: Logout only your own session

**Files:**
- Modify: `app/Http/Controllers/AuthController.php` (`logout`)
- Test: `tests/Feature/Api/LogoutTest.php`

**Interfaces:** Consumes `OtpService::forget`. Route stays public; resolve with `PersonalAccessToken::findToken($request->bearerToken())`. Response `{status: true, message: 'Logout successful'}` in every case.

- [ ] **Step 1: Failing tests:**
  - `test_body_id_cannot_log_out_another_user`: no token, `id` = victim; 200, victim's token count unchanged.
  - `test_valid_token_logs_out_its_owner`: owner's tokens 0, `otp_verified_at` null.
  - `test_stale_and_null_tokens_succeed`: `Bearer 999|nope` and `Bearer null` both 200.
- [ ] **Step 2:** Run `php artisan test --filter=LogoutTest`. Expected: first test FAILS.
- [ ] **Step 3:** Implement as above.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: logout acts only on the bearer token`.

### Task 5: Rate limits and protected queue routes

**Files:**
- Modify: `app/Providers/AppServiceProvider.php`, `routes/api.php`
- Test: `tests/Feature/Api/RateLimitTest.php`

**Interfaces:** Produces limiters `api-login`, `otp-send`, `otp-verify`, `api-logout`, `queue-status`, applied as `throttle:{name}`. Where a limiter returns two limits, give them different `by()` keys (`m:{id}`, `h:{id}`) so they do not share a counter.

- [ ] **Step 1: Failing tests:** 6th login for one email is 429; 4th `send-sms` in a minute is 429; 11th `verify-otp` is 429; 31st logout is 429; the three queue routes are 401 for guests; `actingAs($webUser)` with `Referer: http://localhost/job` gets 200 from `GET /api/queue-status`.
- [ ] **Step 2:** Run `php artisan test --filter=RateLimitTest`. Expected: FAIL.
- [ ] **Step 3:** Register limiters; wrap queue routes in `['auth:sanctum', 'throttle:queue-status']`, keeping route names.
- [ ] **Step 4:** Run `php artisan test --filter='RateLimitTest|OtpTest|LogoutTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `fix: rate limit API auth and protect queue routes`.

### Task 6: Dispatch table and send job

**Files:**
- Create: migration `create_email_dispatches_table`, `app/Models/EmailDispatch.php`, `app/Enums/EmailKind.php`, `app/Services/RemediationEmailComposer.php`, `app/Support/ComposedEmail.php`, `app/Exceptions/MissingEmailData.php`, `app/Jobs/SendDispatchedEmail.php`
- Modify: `app/Services/MailService.php`, `config/mail.php` (`'employer_address' => env('EMPLOYER_EMAIL')`)
- Test: `tests/Feature/Email/SendDispatchedEmailTest.php`

**Interfaces:**
- Table: `id`, `job_id` FK, `kind` string(32), `dedupe_key` string unique, `status` string(16) default `pending`, `attempts` unsigned default 0, `available_at`, `claimed_at`, `sent_at` nullable timestamps, `last_error` text nullable, timestamps; index `(status, available_at)`. `available_at` refines the spec's index so the sweep does not cut a long backoff short.
- `enum EmailKind: string { ResultFailed='result_failed'; ResultPassed='result_passed'; FirstNotice='first_notice'; SecondNotice='second_notice' }`
- `RemediationEmailComposer::templateFor(EmailKind $kind, Job $job): ?MessageTemplate`: data_id 3 / 6 (type `email`) for results, 4 / 5 with `remediation_type` `cat1`|`nc` for notices; active only.
- `RemediationEmailComposer::compose(EmailKind $kind, Job $job): ComposedEmail` (readonly `to`, `subject`, `template`, `data`); throws `MissingEmailData`. Copy placeholders from the three current commands. Differences to keep: failed subject `"{job_remediation_type} - {subject}"`, passed `"Passed - {subject}"`, notices plain subject; `_LINK_` is an `<a>` tag for results and a bare URL for notices.
- `new SendDispatchedEmail(int $dispatchId)`; `handle(RemediationEmailComposer, MailService)`.
- `MailService::sendEmail` signature unchanged; BCC only when `config('mail.employer_address')` is non-empty.

- [ ] **Step 1: Failing tests** (`Mail::fake` cannot see closure mails; use the `array` mailer and count `app('mailer')->getSymfonyTransport()->messages()`):

| Test | Assertion |
|---|---|
| `test_sends_once_when_run_twice` | 1 message; status `sent`, `sent_at` set |
| `test_subject_and_link_match_current_emails` | per kind, as listed above |
| `test_fresh_sending_claim_is_left_alone` | `claimed_at` = now: 0 messages |
| `test_stale_sending_claim_is_taken_over` | `claimed_at` 11 min ago: 1 message |
| `test_transport_failure_returns_row_to_pending` | mocked `MailService` throws: status `pending`, `attempts` 1, `available_at` now+60s, exception rethrown |
| `test_failed_marks_row` | `failed($e)`: status `failed`, `last_error` set |
| `test_blank_installer_email_fails_permanently` | status `failed`, no throw, 0 messages |
| `test_notice_skipped_after_remediation` | status `sent`, `last_error` `skipped: remediation logged`, 0 messages |

- [ ] **Step 2:** Run `php artisan test --filter=SendDispatchedEmailTest`. Expected: FAIL.
- [ ] **Step 3:** Implement. Claim with a single conditional `update` (`pending`, or `sending` with `claimed_at` older than 10 min) and return when it affects 0 rows. `failed()` and missing-data failures log `dispatch_id`, `job_id`, `kind` and `attempts`.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `feat: queued, idempotent email dispatch`.

### Task 7: Result emails go through dispatches

**Files:**
- Create: `app/Services/EmailDispatcher.php`
- Modify: `app/Console/Commands/SendQueuedSmsCommand.php`
- Test: `tests/Feature/Email/QueuedResultEmailsTest.php`

**Interfaces:**
- `EmailDispatcher::record(int $jobId, EmailKind $kind, string $dedupeKey): ?int`: `insertOrIgnore`; id only if newly inserted.
- `EmailDispatcher::sweep(): int`: re-dispatches `pending` rows with `available_at` older than 15 min and `sending` rows with `claimed_at` older than 10 min; sets `available_at = now()` on each.
- Result dedupe key: `"{kind}:{job_id}:{created_at:YmdHis}"`, or `"{kind}:{job_id}:row{id}"` when `created_at` is null.

- [ ] **Step 1: Failing tests** (`Queue::fake`, `Model::preventLazyLoading()`):
  - status 16 and status 3 rows each create one dispatch with the right kind, set `is_sent = 1`, push one job
  - running twice, or two rows with identical `job_id` and `created_at`, gives one dispatch
  - two rows with different `created_at` give two
  - other status, 1 day old: stays 0; 31 days old: becomes 1, no dispatch
  - missing template: stays 0
  - soft-deleted job: row becomes 1, no dispatch, a following good row is still dispatched
  - `queued_sms.deleted_at` set: ignored
  - sweep re-dispatches a 16-minute-old pending row once, not again on an immediate second run, and leaves a row with future `available_at`
- [ ] **Step 2:** Run `php artisan test --filter=QueuedResultEmailsTest`. Expected: FAIL.
- [ ] **Step 3:** Implement: `chunkById(200)` with `job`; per row one transaction around `record` and `is_sent = 1`; dispatch after it commits; then `sweep()`.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: result emails send once`.

### Task 8: First and second notices

**Files:**
- Create: `app/Console/Commands/NoticeEmailCommand.php` (abstract)
- Modify: `app/Console/Commands/FirstNotifEmailCommand.php`, `SecondNotifEmailCommand.php`
- Test: `tests/Feature/Email/NoticeEmailsTest.php`

**Interfaces:** Base class takes `kind(): EmailKind` and `daysAfter(): array` (`['Cat1' => 1, 'NC' => 7]` first, `['Cat1' => 7, 'NC' => 30]` second). Signatures unchanged. Dedupe key `"{kind}:{job_id}"`.

- [ ] **Step 1: Failing tests** (`Queue::fake`, `Model::preventLazyLoading()`): for all four type/command pairs, earliest completion exactly N days ago gives one dispatch and N±1 gives none; running twice gives one; a job with remediation, status other than 16, or no completion gives none.
- [ ] **Step 2:** Run `php artisan test --filter=NoticeEmailsTest`. Expected: FAIL.
- [ ] **Step 3:** Implement with `whereDoesntHave('remediation')`, `chunkById(200)`, eager-loaded completions, and the composer's `templateFor` (no template: skip).
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `fix: notices are recorded once and retried`.

### Task 9: First-deploy cut-off, index and schedule

**Files:**
- Create: migrations `add_is_sent_index_to_queued_sms_table`, `mark_stale_queued_sms_as_handled`
- Modify: `routes/console.php`
- Test: `tests/Feature/Email/DeploySafetyTest.php`

**Interfaces:** Index `(is_sent, id)`. The data migration sets `is_sent = 1` where `is_sent = 0` and `created_at` is older than 7 days, and logs the count and ids so it can be reversed by hand (`down()` does nothing).

- [ ] **Step 1: Failing tests:** running the data migration's `up()` marks an 8-day-old row and leaves a 6-day-old one; each of the three email schedule events has `withoutOverlapping` and `onOneServer` true.
- [ ] **Step 2:** Run `php artisan test --filter=DeploySafetyTest`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `php artisan test --filter='Api|Email|TestDatabaseGuard'`. Expected: all PASS. Run `./vendor/bin/pint --dirty`.
- [ ] **Step 5: Commit** `chore: safe first deploy and locked schedules`.

## Before deploying (needs production access)

1. A queue worker processes `default`.
2. The scheduler runs.
3. `APP_URL` or `SANCTUM_STATEFUL_DOMAINS` matches the web domain.
4. `SELECT COUNT(*) FROM queued_sms WHERE is_sent = 0;`
5. `config:clear` then `config:cache` if production caches config.
6. Stop the scheduler cron and the workers, run `php artisan migrate`, then start both again. An old-code run still in flight could otherwise send rows the new code also hands off.
