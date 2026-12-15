# Branches, staging deploy and production release

## Branches

```
fix/* branches  →  dev  →  stage  →  main
 (our work)      (team)  (staging)  (production)
```

| Branch | Runs on | Rule |
|---|---|---|
| `dev` | nowhere (our working branch) | Finished work is merged here after the tests pass |
| `stage` | `stage-ami.indigo21.com` | Promoted from `dev` for acceptance testing. Fast-forward or merge from `dev` only |
| `main` | production | Merged from `stage` only after the client signs off. Production pulls only `main` |

Hotfix: branch from `main`, fix, merge into `main`, then merge `main` back into `dev` and `stage`.

## Staging server

- EC2 `php8_4-stage-ec2` (i-03e32c66342914985), region eu-west-2, AWS profile `alloc8-prod`. Reach it through SSM only (`aws ssm send-command --document-name AWS-RunShellScript`, then `get-command-invocation`). Put the commands in a JSON file.
- Code: `/var/www/stage-ami.indigo21.com`, owner `apache`. Run git and artisan as `sudo -u apache`.
- **The instance is shared** with other apps. Touch only `stage-ami-queue` and `stage-ami-scheduler` in supervisor. Never restart another app's program.
- Staging database `stage-ami` is used by the client for testing. **Never truncate, wipe, `migrate:fresh` or roll back.** Take a dump before any deploy that has migrations.

### Staging safety settings (kept in the server `.env`, never committed)

| Setting | Value | Why |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `staging` / `false` | |
| `MAIL_MAILER` | `log` | Staging must never email real people. Mail goes to `storage/logs/laravel.log` |
| `VONAGE_API_KEY`, `VONAGE_API_SECRET` | blank (no SMS), **or** set together with `VONAGE_ALLOWED_RECIPIENTS` | Real keys on staging are only allowed together with an allow-list |
| `VONAGE_ALLOWED_RECIPIENTS` | comma-separated test numbers | When set, SMS (including login codes) goes to these numbers only; any other number is skipped and logged |

Numbers match on their last 9 digits, so `+44 7700 900111`, `07700900111` and `447700900111` are the same number.

### Deploy `dev` to staging

1. Locally: `git checkout stage && git pull --ff-only origin stage && git merge dev`. On a conflict, `git merge --abort`, push nothing and report the files.
2. Run `php artisan test`. If anything fails, do not push; `git reset --hard origin/stage` on the local `stage` only.
3. `git push origin stage`, then switch back to `dev`.
4. On the server (as `apache`): check `git status -sb` is clean and on `stage`.
5. If migrations are pending (`php artisan migrate:status | grep -i pending`): dump the database to `/var/backups/stage-ami-<date>/` first.
6. `git pull --ff-only origin stage`, then `php artisan migrate --force`, then `php artisan queue:restart`. Do not run `config:cache` (staging does not cache config).
7. Check: pending migrations 0, `supervisorctl status` shows `stage-ami-queue` and `stage-ami-scheduler` RUNNING, no new errors in `storage/logs/laravel.log`, login page returns 200.

If the pull fails with `Permission denied`, some files or folders in the project are owned by `root` (left over from old root pulls). A failed pull can leave half the files updated, so the site can break until it is finished. Fix: `chown apache:apache` the paths that are not owned by `apache` (everything except `vendor/` and `storage/`), check `git status`, remove only untracked leftovers that are identical to the incoming files, and pull again. Check `git status -sb` is clean before the next deploy.

Supervisor programs (files in `/etc/supervisor/conf.d/`):

- `stage-ami-queue`: `php artisan queue:work database --queue=job-allocation,default --tries=3 --sleep=3 --timeout=300 --verbose`
- `stage-ami-scheduler`: `php artisan schedule:work`

Queue table is `queue_jobs`, failed jobs table is `queue_failed_jobs`.

## Production release (after the client signs off on staging)

Release window: outside UK business hours, 06:00 to 14:00 PH time.

1. Confirm the client's written sign-off for what is on `stage`.
2. Merge `stage` into `main` through a pull request (no direct push). Tests must pass on the merge result.
3. **First release only, switching production from `dev` to `main`:** before pulling, record what production runs now and tag it for rollback:
   `git -C <project> rev-parse HEAD`, then `git tag production-before-<date> <hash>` and push the tag.
4. On the production server: `git fetch origin`, `git checkout main` (first release only), `git pull --ff-only origin main`.
5. `php artisan migrate --force` (check `migrate:status` first and read the pending list).
6. `php artisan config:cache`, `route:cache`, `view:cache`; restart the production queue worker (supervisor program for this project only).
7. Check: pending migrations 0, no new errors in `storage/logs/laravel.log`, login works on the web and the app, a test job allocates, one email goes out once.
8. Server settings (compression, HTTP/2, OPcache, Redis cache) follow `docs/deploy/phase-1-server-settings.md`. Deploy the code first.

### Rollback

- Code: `git checkout <previous commit or tag>` and `php artisan config:cache`; restart the queue worker.
- Database: migrations are additive. Rolling back is only needed if a migration itself failed. One migration (the `jobs` index) has no `down()`; do not roll it back. Restore from the dump only as a last resort.

## Rules

- Staging only uses `stage`; production only uses `main`.
- Never push to `main` without the user's go-ahead.
- Never paste keys or passwords into commands, tickets or chat.
