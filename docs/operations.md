# Queue and scheduler operations

This runbook describes the database-backed queue and task-reminder scheduler currently included in the project. It covers local development and the operational commands available to an operator. It is not a complete production deployment or monitoring setup.

## How task reminders are processed

1. Laravel's scheduler evaluates `tasks:send-due-reminders` every minute. The schedule uses `withoutOverlapping()` to avoid concurrent executions on the same cache store.
2. The command selects incomplete tasks with a due date between now and the next 24 hours, where `reminder_dispatched_at` is still null.
3. It queues a `TaskDueReminder` database notification for the assignee, or the task creator when no assignee is set.
4. The task's `reminder_dispatched_at` timestamp is set after the notification is dispatched. This prevents the scheduled command from enqueuing the same reminder again.
5. A queue worker processes the notification job and writes the notification to the `notifications` table.

The queue connection is `database`. Pending jobs are stored in `jobs`; jobs that exhaust their attempts are stored in `failed_jobs`. The configured failed-job driver is `database-uuids`, so the identifier shown by `queue:failed` is a UUID.

## Worker settings

The default database connection uses `DB_QUEUE_RETRY_AFTER=90` seconds. The Docker worker uses:

- `--sleep=3`: wait up to three seconds when the queue is empty.
- `--tries=3`: allow up to three attempts before recording a failed job.
- `--backoff=5`: wait five seconds before retrying a failed attempt.
- `--timeout=60`: stop a worker that spends more than 60 seconds on a job.

Keep the worker timeout lower than the connection's `retry_after` value. This gives the worker time to stop before the queue makes the reserved job available to another worker. If you change `DB_QUEUE_RETRY_AFTER`, update the worker timeout accordingly. The Docker image installs PHP's `pcntl` extension, which Laravel uses for worker timeout handling.

## Expired API token cleanup

Registration and login issue Sanctum personal access tokens with an explicit `expires_at` timestamp. The default lifetime is 30 days and can be changed with `SANCTUM_TOKEN_EXPIRATION` (minutes). Expired tokens are rejected by Sanctum immediately; the scheduled `sanctum:prune-expired --hours=24` command removes database records that have been expired for at least 24 hours.

Confirm the cleanup task is registered:

~~~bash
php artisan schedule:list
~~~

Run the cleanup manually when needed:

~~~bash
php artisan sanctum:prune-expired --hours=24
~~~

The daily cleanup is storage housekeeping, not the mechanism that enforces expiry. Do not rely on pruning to make an expired token invalid.

## Local development

Run the worker and scheduler in separate terminals:

~~~bash
php artisan queue:work database --sleep=3 --tries=3 --backoff=5 --timeout=60
~~~

~~~bash
php artisan schedule:work
~~~

Inspect the registered schedule:

~~~bash
php artisan schedule:list
~~~

Run the reminder command manually when debugging:

~~~bash
php artisan tasks:send-due-reminders
~~~

The command only queues reminders for eligible tasks that have not already been dispatched. Running it manually does not process the queued notification; the worker must still be running.

## Docker Compose

Check service state and follow worker/scheduler logs:

~~~bash
docker compose ps
docker compose logs --tail=100 -f queue
docker compose logs --tail=100 -f scheduler
~~~

Inspect the schedule and failed jobs:

~~~bash
docker compose exec scheduler php artisan schedule:list
docker compose exec queue php artisan queue:failed
~~~

Retry one failed job by the UUID shown in the failed-job list:

~~~bash
docker compose exec queue php artisan queue:retry <uuid>
~~~

Remove a failed-job record without retrying it:

~~~bash
docker compose exec queue php artisan queue:forget <uuid>
~~~

Gracefully ask the worker to restart after its current job:

~~~bash
docker compose exec queue php artisan queue:restart
~~~

The queue, scheduler, and application containers share the project's storage volume, including the configured file cache. The restart signal is therefore visible to the worker in this single-host Compose setup. After the worker exits, the Compose restart policy starts the service again; confirm with `docker compose ps`.

To run the reminder command manually inside the Compose environment:

~~~bash
docker compose exec scheduler php artisan tasks:send-due-reminders
~~~

## Recovering failed jobs

1. Read the queue worker logs and list failed jobs with `php artisan queue:failed`.
2. Record the failed job UUID and inspect its exception and payload in the trusted application environment. Do not paste tokens, personal data, or full payloads into public issue reports.
3. Fix the underlying cause first, such as a missing migration, invalid configuration, or an application exception.
4. Retry only the affected job:

   ~~~bash
   php artisan queue:retry <uuid>
   ~~~

5. Watch the worker logs and confirm the failed-job entry is removed after successful processing. For a task reminder, also confirm that the expected notification appears in the authenticated notification inbox or the `notifications` table.

`php artisan queue:retry all` retries every recorded failed job. Use it only after reviewing the entire failed-job list and fixing the relevant causes. `php artisan queue:flush` permanently removes all failed-job records without processing them; treat it as a destructive cleanup operation. `queue:forget` removes only the selected failed-job record and does not retry it.

For task reminders, a failure after the notification has been queued is recovered by retrying that failed queue job. The scheduler has already set `reminder_dispatched_at`, so rerunning the reminder command will not enqueue the same task again. Queue delivery is at-least-once: if a worker performs a side effect and then fails before acknowledging the job, a retry can repeat that side effect. Check the notification state before retrying when the failure point is unclear.

## Production scheduling and worker supervision

The development Compose stack runs one scheduler process and one queue worker. A production host needs a process manager or container orchestrator to keep workers alive and restart them after failures or deployments. Run the worker with the same timeout/retry relationship described above, and configure the process manager to restart it when it exits.

On a single production host, register Laravel's scheduler with the system cron service. Replace the example path and PHP executable with the values for the deployment:

~~~cron
* * * * * cd /path/to/laravel-crm-api && php artisan schedule:run >> /dev/null 2>&1
~~~

The scheduler's `withoutOverlapping()` lock is stored in the configured cache. The current project defaults to the file cache. If multiple scheduler instances run on different hosts, configure a shared lock-capable cache store before enabling them; independent local file caches do not coordinate locks across hosts.

After deploying code changes, gracefully restart long-running workers with `php artisan queue:restart` and let the process manager start replacement workers. The restart signal uses the cache store, so all relevant worker processes must be able to see the same cache data.

The `/api/v1/health/ready` endpoint verifies database connectivity only. It does not report queue-worker or scheduler health. Monitor worker/scheduler logs and failed jobs separately. Production alerting, shared-cache provisioning, secrets management, backups, and deployment automation are not configured by this runbook and must be addressed before production use.
