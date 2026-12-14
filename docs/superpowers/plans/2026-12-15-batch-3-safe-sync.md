# Batch 3: Safe Mobile Sync Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Apply the installed app's changes without ever executing its SQL.

**Architecture:** A small parser turns a statement into table, operation and values. An applier checks ownership and writes with the query builder. The endpoint records each request and decides applied, repeat, held or retry.

**Tech Stack:** Laravel 12, PHP 8.3, MySQL 8, PHPUnit 11.

**Spec:** `docs/superpowers/specs/2026-12-15-batch-3-safe-sync-design.md`

## Global Constraints

- Branch `fix/batch-3-safe-sync`. Commit per task. Do not push.
- Tests only against `agility-test-db` (port 3399): `php artisan test --filter='Tests\\Feature\\(Api|Email|Allocation|Logging|Config|Sync|TestDatabaseGuard|TestSchema)'`.
- No statement text from a request reaches `DB::statement`, `DB::unprepared` or a raw expression.
- Logs carry ids and reasons, never the statement.
- Status values: number-based job updates 1, 2, 15, 23; survey completion 3 or 16 with invoice status 2; `is_sent` 0.
- Repeat window 24 hours; applied rows kept 30 days. Statement limit 65535 characters.
- No app change, no new package.

## Review Focus

1. A comment holding quotes, backslashes, `?`, `;` or newlines: stored exactly as typed.
2. An older app's job update without `AND job_status_id IN (1, 2, 25)`: applied, with the condition.
3. A photo whose survey has not arrived: 500, so the phone retries.
4. A job number pattern that is a substring of another job's number: only the exact job.
5. Two identical requests at once: one change.

---

### Task 1: Statement parser

**Files:** Create `app/Services/Sync/StatementParser.php`, `app/Services/Sync/ParsedStatement.php`, `app/Services/Sync/UnsupportedStatement.php`; test `tests/Feature/Sync/StatementParserTest.php`.

**Interfaces (produces):**
- `StatementParser::parse(string $sql): ParsedStatement`, throws `UnsupportedStatement` (message is the reason, without any statement text).
- `ParsedStatement`: readonly `string $operation` (`insert`|`update`), `string $table`, `array $values` (column => string|int|float|null), `array $increments` (column names), `?string $keyColumn`, `string|int|null $key`, `bool $openOnly`.

Accepted grammar: `INSERT INTO t (cols) VALUES (literals)`, one row; `UPDATE t SET col = literal | col = col + 1 [, …] WHERE col (=|LIKE) literal [AND job_status_id IN (1, 2, 25)]`. A literal is a single-quoted string (`''` is the only escape), a number or `NULL`. Nothing may follow.

- [ ] **Step 1: Failing tests:** app-formatted insert and each job update parse to the expected fields; quotes, backslash, `?`, `;`, newline survive; `openOnly` true with the condition; rejected: two statements, trailing text, `OR 1=1`, subquery, function call, comment, multi-row insert, column/value count mismatch, repeated column, `DROP`, `DELETE`, `SELECT`, unterminated string, `max_noshow = max_noshow + 2`, `a = b + 1`.
- [ ] **Step 2:** Run the Global Constraints filter. Expected: new tests FAIL.
- [ ] **Step 3:** Implement as a tokenizer plus recursive reader; no statement-wide regex.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `feat: parse the app's sync statements`.

### Task 2: Applier with ownership checks

**Files:** Create `app/Services/Sync/SyncApplier.php`, `app/Services/Sync/NotReady.php`; test `tests/Feature/Sync/SyncApplierTest.php`, helper `tests/Support/BuildsSyncStatements.php` (`appSql(string $template, array $params): string`, the PHP twin of `formatSqlQueryWithParams`, plus the app's templates verbatim).

**Interfaces:**
- Consumes `ParsedStatement`.
- `SyncApplier::apply(ParsedStatement $statement, User $user): void`; throws `UnsupportedStatement` (not allowed or not theirs) or `NotReady` (parent survey or photo not there yet).

Allowed columns per table are those in the app's templates under `SurveyorsApp/util/db`. Job-number keys are stripped of leading and trailing `%` and match that number or `number-%` (the group), limited to the sender's jobs.

- [ ] **Step 1: Failing tests:** each app statement changes the expected row; another inspector's job is rejected for every table and unchanged; booking with another `user_id` or `property_inspector_id` rejected; unknown column or table (`users`) rejected; disallowed status rejected; old job update leaves a closed job alone; substring number touches nothing else; photo before survey throws `NotReady`; `is_sent` 1 rejected.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Rerun. Expected: PASS.
- [ ] **Step 5: Commit** `feat: apply sync changes with ownership checks`.

### Task 3: Endpoint, records and clean-up

**Files:** Modify `TempSyncLogsController`, `TempSyncLogs`, `DataSyncController`, `routes/console.php`; create `database/migrations/2026_12_15_000000_add_status_to_temp_sync_logs_table.php`; delete `app/Console/Commands/StoreSyncLogsCommand.php`; test `tests/Feature/Sync/StoreQueryTest.php`.

**Interfaces:** Consumes `StatementParser`, `SyncApplier`. Columns `user_id`, `hash` char(64), `status` (`applied`|`held`), `reason`; index `(user_id, hash)`.

Behaviour: non-inspector 403; lock `sync:{user id}`, busy 503; repeat 200; apply and record in one transaction; `UnsupportedStatement` records `held`, logs `security`, 200; `NotReady` 503; other errors 500. The migration sets existing rows to `held`, reason `pending at upgrade`.

- [ ] **Step 1: Failing tests:** applied 200 with blank `sql_query`; repeat changes nothing (no-show counts once), and applies again after 25 hours; held row keeps the text and the job is unchanged; `DROP TABLE users` held and the table remains; database error 500 with no row; photo first 503; `fetch-data` returns `[]` for `temp_sync_logs`; prune removes old applied rows only; no `DB::statement` in `app/`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement. Prune with `MassPrunable` and a daily `model:prune`.
- [ ] **Step 4:** Run the Global Constraints filter. Expected: all PASS.
- [ ] **Step 5: Commit** `fix: stop executing SQL sent by the app`.

## Deploy

Let the old command empty `temp_sync_logs`, pull, `php artisan migrate --force`, restart workers, check `held` rows next day.
