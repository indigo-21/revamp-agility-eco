# Phase 1: deploy and server settings (AWS, Amazon Linux, Apache 2.4)

Do this after hours. Each section is separate: apply one, check it, then the next. Package names can differ between Amazon Linux releases, so confirm with `dnf search` first. Back up any file before editing it.

## 1. Deploy the code

```bash
git pull
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

No migrations and no new packages. Restart the queue worker as usual.

Check: Manage Jobs, the three exception lists, Document Exception and Account Reconciliation open; CSV downloads all filtered rows; Invoice works.
Undo: `git revert` the merge, then run the same cache commands.

## 2. Compression and browser caching

Create `/etc/httpd/conf.d/performance.conf`:

```apache
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css application/javascript text/javascript application/json image/svg+xml
</IfModule>

# Only our code's files. Uploaded photos (/storage) can be replaced under the
# same name, so browsers must not keep them.
<IfModule mod_expires.c>
    <LocationMatch "^/(assets|build|plugins|dist)/">
        ExpiresActive On
        ExpiresDefault "access plus 30 days"
    </LocationMatch>
</IfModule>
```

```bash
sudo apachectl configtest
```

```bash
sudo systemctl reload httpd
```

Check (both headers should appear):

```bash
curl -sI -H 'Accept-Encoding: gzip' https://agilityeco.net/dist/css/adminlte.min.css | grep -iE 'content-encoding|cache-control'
```

Undo: delete the file and reload. Our own scripts carry `?v=`, so caching never serves an old copy after a deploy. The files under `plugins/` and `dist/` do not; if you ever upgrade one, users may keep the old copy for up to 30 days.

## 3. HTTP/2

If HTTPS ends at an AWS load balancer, it already does HTTP/2 and nothing is needed here. Otherwise:

```bash
httpd -V | grep MPM
```

Only continue if it says `event` (or `worker`). With `prefork` (PHP running inside Apache), skip this; changing that is a bigger job.

```bash
sudo dnf install mod_http2
```

Add `Protocols h2 http/1.1` to the HTTPS virtual host, then `apachectl configtest` and reload.

Check (should print `2`):

```bash
curl -s -o /dev/null -w '%{http_version}\n' https://agilityeco.net/login
```

Undo: remove the `Protocols` line and reload.

## 4. PHP OPcache

The likely reason simple pages take 1.5 s, not yet confirmed. Check what the web server (not the command line) uses: look at `phpinfo()` on a temporary, private page, then delete the page.

If it is off:

```bash
sudo dnf install php8.3-opcache
```

Add to `/etc/php.d/10-opcache.ini`:

```ini
opcache.enable=1
opcache.memory_consumption=192
opcache.max_accelerated_files=20000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
```

Restart `php-fpm` (or `httpd`). Undo: `opcache.enable=0` and restart. If it was already on, tell me the page's server time again and we look further.

## 5. Redis for the cache

The cache holds login codes, rate-limit counters and the job-allocation and sync locks. Redis makes these quicker and takes the load off MySQL. It will not by itself make the list pages faster.

```bash
sudo dnf install redis6 php8.3-pecl-redis6
```

```bash
sudo systemctl enable --now redis6
```

Keep Redis on 127.0.0.1 (the default). AWS ElastiCache also works; put its address in `REDIS_HOST`, set `REDIS_PASSWORD` if it has one, and write the address as `tls://address` if encryption is turned on. In `.env`:

```ini
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

```bash
php artisan config:cache
```

Restart `php-fpm` or `httpd`, and the queue worker. Check:

```bash
php artisan tinker --execute="Cache::put('ping', 'ok', 60); echo Cache::get('ping');"
```

It should print `ok`. Then log in on a phone with a code.

Notes:
- Switching drops current login codes and counters; anyone mid-login asks for a new code.
- If Redis stops, logging in (web and app), app sync, every rate-limited request and job allocation fail until it is back.
- Leave `QUEUE_CONNECTION=database`. Moving the queue would strand jobs already waiting.
- Undo: `CACHE_STORE=database`, then `php artisan config:cache`.
