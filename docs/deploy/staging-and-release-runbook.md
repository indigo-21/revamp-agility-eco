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

**Status (2026-12-16):** SMS is on for staging with real keys and an allow-list of two test numbers (kept only in the server `.env`, not in git). Any other number is skipped and logged. Real keys were restored from `/var/backups/stage-ami-20261215/env.bak`; the `.env` before the change is `/var/backups/stage-ami-20261216/env.before-sms`.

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

## Production servers (verified 2026-12-16, read-only)

- The production code is the folder `websites/prod/agilityeco.net` on shared storage (EFS `php81-prod-efs`). **A change in that folder is live on every web server at once.**
- The SFTP instance `sftp-awscloud-ec2` (i-045d080d594d7cecd, host `sftp-dev.indigo21.com`) mounts it at `/root/websites/prod`. Staging is `/root/websites/stage` (EFS `php81-stage-efs`), the same folder the staging server serves. This instance has git 2.40.1. The web instances have no git.
- `agilityeco.net` points to Elastic IP 16.60.26.112 on `agilityeco-2026-03-10` (i-058fc13aedc2ad5e4). A second instance named `agilityeco` (i-0d891847f2765d9cf) exists; its role is not confirmed. Confirm which web servers mount the folder and which one runs the production queue worker before release night.
- Production database is MySQL 8.4.11 (same as staging).
- Before Release 1 production is on branch `dev` at `da4e035dbbefb101acbc0800aaa990ab660836fd` (last pull 2026-10-30). Local tag `prod-before-release-1` points at it.
- The production folder has local changes that are not in git: `composer.lock` (about 2,200 lines differ from the repo, so someone ran a Composer update on the server), `package-lock.json` (1 line), the file mode of `storage/logs/.gitignore`, two stray files whose names start with `)` and `=`, and 136 files owned by `root`. Our commits do not touch these three files, so a pull does not conflict. A later release that changes `composer.lock` will conflict: handle it then.
- The git remote is HTTPS and `apache` has no credentials on the SFTP instance. Pulls run as `root` in an interactive shell, which leaves `root`-owned files behind. Fix the ownership after every pull (step 5).

### Production queue and scheduler (read from the live process list, 2026-12-16)

**Status: clean-up done on 2026-12-16 at 03:54 UTC.** One supervisor, one worker (`--queue=job-allocation,default`) and one scheduler now run. The config backups are `/root/agilityeco-queue.conf.bak-20261216` and `/root/supervisord.conf.bak-20261216`. The text below records how it was found and what was done. Still open: a systemd unit so supervisord starts after a reboot, and `supervisorctl reread && supervisorctl update` instead of starting a second supervisord at each deploy.


The server `agilityeco-2026-03-10` (10.0.0.236) runs, all as `apache`:

- **Three `supervisord` processes** (started 22 Apr, 22 Sep and 30 Oct), none reachable by `supervisorctl` (`/tmp/supervisor.sock` is missing).
- **Three `schedule:work` processes** (one under each supervisord). Every scheduled command runs up to three times a minute. This is a cause of the duplicate SMS and emails.
- **Three queue workers** (8 Sep with no supervisord above it, 22 Sep, 30 Oct), all started with `--queue=job-allocation` only.
- Cron has only the system `0hourly` entry.

**Release 1 needs a worker change.** `SendDispatchedEmail` is queued on the `default` queue. The production workers do not read `default`, so after the release emails would be queued and never sent. Before the pull, the production worker command must be:

`php artisan queue:work database --queue=job-allocation,default --tries=3 --sleep=3 --timeout=300 --verbose`

How it got this way (read from the server, 2026-12-16): supervisord is started by hand, there is no systemd unit, and its socket and pid files are in `/tmp`, which gets cleaned. With the socket gone `supervisorctl` cannot connect, so each deploy someone started a new `supervisord` (22 Apr, 22 Sep, 30 Oct) and the old ones kept running. The programs are defined in `/etc/supervisor/conf.d/agilityeco-queue.conf` and `agilityeco-scheduler.conf` (directory `/var/www/agilityeco.net`, user `apache`, `stopwaitsecs=3600` on the queue). The 8 Sep worker is a child of the 22 Apr supervisord. After a reboot nothing starts these processes.

Clean-up (user runs it in the release window, before the pull; each step is checked before the next):

1. Stop all three supervisors. Their children stop with them (a worker finishes its current job first):
   `kill -TERM <pid of each supervisord>` (get the pids with `ps -eo pid,args | grep '[s]upervisord'`). Check `ps -eo pid,args | grep -E '[q]ueue:work|[s]chedule:work|[s]upervisord'` prints nothing.
2. In `/etc/supervisor/conf.d/agilityeco-queue.conf` change the command to `--queue=job-allocation,default` (rest unchanged).
3. In `/etc/supervisord.conf` move the socket and pid out of `/tmp`: `file=/run/supervisor.sock`, `serverurl=unix:///run/supervisor.sock`, `pidfile=/run/supervisord.pid`.
4. Start one supervisor: `/usr/local/bin/supervisord -c /etc/supervisord.conf`. Check `supervisorctl status` shows `agilityeco-queue:agilityeco-queue_00` and `agilityeco-scheduler` RUNNING, and the `ps` command above shows exactly one supervisord, one worker and one scheduler.
5. Optional, later: a systemd unit so supervisord starts after a reboot. From now on use `supervisorctl reread && supervisorctl update` (or `restart`), never start a second supervisord.

## Production release (after the client signs off on staging)

Release window: outside UK business hours, 22:00 to 06:00 UK (06:00 to 14:00 PH time). The user runs production commands; do not run anything on production without their go-ahead.

**Before the night**

1. Written sign-off from the client for what is on `stage`.
2. Merge `stage` into `main` through a pull request (no direct push). Tests must pass on the merge result. Check `main` contains production's old `main` (`git merge-base --is-ancestor <old main hash> origin/main`).
3. Push the rollback tag: `git push origin prod-before-release-1` (with the user's go-ahead).
4. Take an RDS snapshot of the production database (user, in the AWS console).
   Fix the queue and scheduler processes first (see "Production queue and scheduler").
5. Save the local changes for the record: `git -c safe.directory=$PWD diff > /root/prod-local-changes-<date>.diff` (outside the web folder).

**Release**

1. On the SFTP instance: `cd /root/websites/prod/agilityeco.net`. Check `git -c safe.directory=$PWD status -sb` shows branch `dev` and only the known local changes above.
2. `git -c safe.directory=$PWD fetch origin`, then `git -c safe.directory=$PWD checkout main` (first release only), then `git -c safe.directory=$PWD pull --ff-only origin main`. Everything is live as soon as the files change, so do step 3 straight away.
3. On a web server (SSM or SSH), in the project folder as `apache`: `php artisan migrate:status` and read the pending list, then `php artisan migrate --force`.
4. `php artisan config:cache && php artisan route:cache && php artisan view:cache` once (the cache files are on the shared storage). Then `php artisan queue:restart` (workers on all servers stop and restart if they share the database cache). Restart the supervisor program of this project only on the server that runs it.
5. Fix ownership of files created by the root pull: `find /root/websites/prod/agilityeco.net -path '*/vendor' -prune -o -path '*/storage' -prune -o -path '*/.git' -prune -o -path '*/node_modules' -prune -o -user root -exec chown apache:apache {} +`. Do the same check for `bootstrap/cache` (the caches from step 4 must be owned by `apache`).
6. Check: pending migrations 0, no new errors in `storage/logs/laravel.log`, login works on the web and with the current app (2.4.0), a test job allocates, one email goes out once, queue `queue_failed_jobs` is empty.
7. Server settings (compression, HTTP/2, OPcache, Redis cache) follow `docs/deploy/phase-1-server-settings.md`. Deploy the code first.

### Rollback

1. **Database first.** The migration `2026_12_16_000001_add_booking_key_to_jobs_and_bookings` must be rolled back while the new code is still there. Old code sends every column to the phones, so a leftover `booking_key` column breaks the current app's sync:
   `php artisan migrate:rollback --path=database/migrations/2026_12_16_000001_add_booking_key_to_jobs_and_bookings.php --force`.
   Use `--path`, never a plain `migrate:rollback`: one earlier migration (the `jobs` index) has no `down()`.
2. Code: on the SFTP instance `git -c safe.directory=$PWD checkout prod-before-release-1` (a detached HEAD, which is fine for a rollback).
3. Fix ownership (release step 5), `php artisan config:cache`, `php artisan queue:restart`.
4. Other migrations are additive and stay in place. Restore the snapshot only as a last resort.

## Rules

- Staging only uses `stage`; production only uses `main` (after Release 1).
- Do not pull in the production folder before release night: it is live at once on every web server.
- Never push to `main` without the user's go-ahead.
- Never paste keys or passwords into commands, tickets or chat.

## Release 2: extra steps for the Phase 3 package update

Do not promote Phase 3 to `stage` until Release 1 is on `main`, or it becomes part of Release 1.

Production has uncommitted changes to `composer.lock` and `package-lock.json` (someone ran `composer update` on the server). Phase 3 changes both files, so **the pull will be refused** until they are set aside. In the release window:

1. Before the night, read only: compare the installed versions on production (`composer show`) with our `composer.lock`, and check Composer is available there.
2. Back up both files outside the web folder, then `git checkout -- composer.lock package-lock.json`.
3. Pull, then run `composer install --no-dev --optimize-autoloader` straight away. `vendor/` is shared storage, so this changes the live site at once.
4. Rebuild caches, `php artisan queue:restart`, and check login, Manage Jobs and one export.
5. Rollback: check out the previous tag and run `composer install` again.


## Branch protection (set 2026-12-16)

- `main`: changes only by pull request (0 approvals needed), no force-push, no deletion; applies to admins.
- `stage`, `dev`: no force-push, no deletion.
- **After Release 2** (when the CI workflow is on `main`): add `tests` as a required check on `main`. Adding it earlier would block the Release 1 pull request, because `stage` has no CI workflow.
