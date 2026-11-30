# Production deployment guide

> **Status:** Provider-neutral deployment reference. This repository does not currently include provider-specific infrastructure-as-code, a production Compose file, or an automated deployment workflow. Follow this guide as an operator checklist and adapt the examples to the target host.

## 1. Deployment baseline

The application targets:

- PHP 8.3 or newer and Composer 2.
- MySQL 8 or newer.
- The PHP extensions installed by the project image: `bcmath`, `intl`, `mbstring`, `opcache`, `pcntl`, `pdo_mysql`, and `zip`.
- A web server or reverse proxy that sends PHP requests to PHP-FPM and serves the Laravel `public/` directory only.
- A process manager for the queue worker and a cron entry for Laravel's scheduler.
- HTTPS for all public traffic.

The checked-in Docker Compose stack is for local development and CI smoke testing. Its default database credentials, file cache, and single-host service layout are not a production deployment template.

## 2. Prepare infrastructure

1. Provision a supported PHP runtime, PHP-FPM, Composer 2, and MySQL 8.
2. Create a dedicated application database and database account. Use a separate, temporary migration credential with schema-change privileges where practical; the runtime account should have only the permissions the application needs.
3. Restrict database network access to the application and migration hosts.
4. Configure HTTPS at the web server or trusted ingress. Redirect HTTP to HTTPS and renew certificates automatically.
5. Decide where application logs, backups, and secrets will be stored before accepting real customer data.

Do not expose MySQL to the public internet. Do not reuse the local Compose passwords or commit production secrets to Git.

## 3. Configure production environment

Create the production `.env` file from a secret manager or a securely provisioned file. At minimum, set and verify:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com

DB_CONNECTION=mysql
DB_HOST=your-private-database-host
DB_PORT=3306
DB_DATABASE=your_database
DB_USERNAME=your_runtime_user
DB_PASSWORD=provided-by-secret-manager

QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=90

SANCTUM_TOKEN_EXPIRATION=43200
```

Personal access tokens expire after 30 days by default. Set `SANCTUM_TOKEN_EXPIRATION` to a positive number of minutes that matches the application's security and client-session requirements. The expiration is evaluated against token creation time, so deploying a shorter lifetime will also reject existing tokens older than that limit; plan for affected API clients to authenticate again. Keep this value consistent across all application instances.

Also choose production-appropriate values for `LOG_CHANNEL`, `LOG_LEVEL`, `CACHE_STORE`, and `SESSION_DRIVER` based on the host's logging and shared-service design. The repository's example file is for local development; do not copy its credentials or debug settings unchanged.

Generate `APP_KEY` once in a trusted environment if the application does not already have one, then store it as a secret and keep it stable across releases. Do not run `key:generate` on every deployment: changing the key can invalidate encrypted application data and client sessions.

Keep the environment file outside the public web root, restrict its file permissions, and ensure it is not included in release artifacts or logs. Set `APP_DEBUG=false` before exposing the service.

### Single-host and multi-host considerations

The current project defaults to the file cache and file sessions. This is suitable only when the application, queue worker, and scheduler share the same host and storage. If the application is scaled across multiple hosts:

- Configure a shared, lock-capable cache store before running more than one scheduler instance. The scheduler uses `withoutOverlapping()`, and queue worker restart signals also use the cache.
- Configure shared session storage or deliberate sticky-session behavior if file sessions are retained.
- Ensure all application and worker hosts use the same database, application key, and compatible release.
- Do not assume local files or container volumes are shared between hosts.

A shared cache backend is not provisioned by this repository; configure and test it as part of the target infrastructure before horizontal scaling.

## 4. Build and release the application

From the application release directory:

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
```

Use the committed `composer.lock`; do not run `composer update` as part of a deployment.

Ensure the production environment is available to Artisan, then run the reviewed database migrations:

```bash
php artisan migrate --force
```

Take and verify a database backup before schema changes. Run migrations once per release, not independently on every application replica. Review migrations for table locks and compatibility with the currently running application before deploying to a busy system.

Cache framework metadata after environment configuration and migrations:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

If a deployment changes configuration or routes, rebuild these caches for the new release. Do not edit the environment file while relying on a stale configuration cache.

Make sure the PHP-FPM user can write to `storage/` and `bootstrap/cache/`, while keeping application source and the environment file non-writable by the web process where possible.

## 5. Web server configuration

Point the virtual host's document root to the release's `public/` directory, never to the repository root. A minimal Nginx PHP-FPM location can follow this pattern; replace the paths, host name, and PHP-FPM socket for the target system:

```nginx
server {
    listen 80;
    server_name api.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name api.example.com;

    ssl_certificate /etc/letsencrypt/live/api.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/api.example.com/privkey.pem;

    root /var/www/laravel-crm-api/current/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

Use a separate TLS-enabled server block or a trusted HTTPS ingress and redirect plain HTTP to HTTPS. Confirm that the reverse proxy forwards the original scheme and host correctly. If Laravel is behind a proxy, configure trusted proxies for the actual proxy addresses; do not blindly trust arbitrary forwarded headers.

## 6. Run the queue worker

Task reminders are queued through Laravel's database queue. Keep the worker timeout lower than the queue connection's `retry_after` value. The current documented relationship is:

- `DB_QUEUE_RETRY_AFTER=90` seconds.
- Worker `--timeout=60` seconds.
- `--tries=3` attempts and `--backoff=5` seconds.

Example worker command:

```bash
php artisan queue:work database --sleep=3 --tries=3 --backoff=5 --timeout=60
```

Run it under Supervisor, systemd, or the target container orchestrator so it starts on boot and restarts after an unexpected exit. Example Supervisor program (adjust paths and user):

```ini
[program:laravel-crm-api-worker]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php /var/www/laravel-crm-api/current/artisan queue:work database --sleep=3 --tries=3 --backoff=5 --timeout=60
directory=/var/www/laravel-crm-api/current
user=www-data
autostart=true
autorestart=true
numprocs=1
stopasgroup=true
killasgroup=true
stopwaitsecs=70
redirect_stderr=true
stdout_logfile=/var/log/supervisor/laravel-crm-api-worker.log
```

After deploying code, gracefully signal workers to restart so they load the new release:

```bash
php artisan queue:restart
```

The restart signal uses the configured cache store. All workers that must receive the signal need to share that cache. Monitor worker logs and the failed-job table; a healthy HTTP response does not prove that the queue is being processed.

See [Queue and scheduler operations](operations.md) for failed-job inspection, retry, and recovery commands.

## 7. Schedule task reminders

The project registers `tasks:send-due-reminders` every minute and uses `withoutOverlapping()`. On a single scheduler host, add one cron entry:

```cron
* * * * * cd /var/www/laravel-crm-api/current && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Check the registered schedule after deployment:

```bash
php artisan schedule:list
```

Run one scheduler instance initially. Multiple scheduler hosts require a shared lock-capable cache store; independent local file caches do not prevent duplicate scheduled executions across hosts.

## 8. Verify the release

After deployment, verify both application liveness and database readiness:

```bash
curl --fail https://api.example.com/api/v1/health
curl --fail https://api.example.com/api/v1/health/ready
```

- `GET /api/v1/health` confirms the Laravel application is responding.
- `GET /api/v1/health/ready` checks database connectivity and returns HTTP 503 when that check fails.

The readiness endpoint does **not** verify queue-worker health, scheduler execution, or notification delivery. Verify those separately through the process manager, application logs, the failed-jobs table, and a controlled reminder/notification check. Do not expose detailed exception messages or secrets in public health responses.

## 9. Backups, monitoring, and recovery

Before production use, establish and test:

- Automated MySQL backups with encryption, retention, and off-host storage.
- A documented restore procedure, including periodic restore drills.
- Monitoring for HTTP error rates, database availability, disk capacity, queue depth/age, failed jobs, worker restarts, and scheduler execution.
- Alerts for sustained queue backlog and failed jobs.
- A data-retention and deletion policy for customer records, notes, tokens, and notifications.
- A rollback plan for application releases and a forward-fix strategy for database migrations.

The project currently exposes application liveness and database readiness only. It does not include a metrics endpoint, external alerting integration, backup automation, or deployment rollback automation.

Queue delivery is at-least-once. A job may repeat a side effect if a worker fails after performing that effect but before acknowledging the job. Review the notification state before retrying an ambiguous failure; see the operations runbook for details.

## 10. Deployment checklist

- [ ] Production host and private MySQL 8 instance provisioned.
- [ ] HTTPS configured and HTTP redirected.
- [ ] Web root points only to `public/`.
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, and a stable secret `APP_KEY` configured.
- [ ] Production database credentials and other secrets stored securely.
- [ ] `SANCTUM_TOKEN_EXPIRATION` set consistently across application instances and communicated to API clients.
- [ ] `composer install --no-dev` completed from the committed lockfile.
- [ ] Database backup completed and restore procedure known.
- [ ] Migrations reviewed and run once with `--force`.
- [ ] Configuration, route, and view caches rebuilt.
- [ ] PHP-FPM can write to `storage/` and `bootstrap/cache/`.
- [ ] Queue worker supervised with timeout lower than `retry_after`.
- [ ] Scheduler registered once per host group and protected by a shared lock store if multi-host.
- [ ] Liveness and database-readiness endpoints verified over HTTPS.
- [ ] Queue processing, failed-job alerts, backups, and restore procedures verified.

This guide describes the deployment responsibilities and current application behavior; completing the checklist on a real host is still required before describing the project as deployed or production-ready.
