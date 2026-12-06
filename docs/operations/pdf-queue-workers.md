# PDF queue worker operations

## Safety boundary

Never start a worker until `php artisan about` and `php artisan
rikms:pdf-jobs:reconcile --expect-database=<database>` confirm the intended database.
The reconciliation command is read-only unless all of the following are supplied:

- `PDF_JOB_RECONCILIATION_EXECUTION_ENABLED=true` in the operator-controlled environment;
- `--execute`;
- one or more explicit `--job=<id>` options;
- `--confirm=PROCESS_VALIDATED_PDF_JOB`;
- the exact `--expect-database=<database>` identity.

Execution never clears the queue and never processes an unselected or non-ready row.

## Windows and Laravel Herd development

Use the database queue, the `health,ai-processing,default` queue list, and one worker.
Do this only after the approved database cutover; the commands below are documentation,
not authorization to run a worker against a recovery database:

```powershell
herd db:connection
php artisan rikms:pdf-jobs:reconcile --expect-database=rikms
herd processes:start queue
herd processes
herd processes:output queue
```

Configure the Herd `queue` process with this command (or run it in a supervised
foreground terminal during an approved development test):

```powershell
php artisan queue:work database --queue=health,ai-processing,default --sleep=3 --tries=3 --backoff=10 --timeout=120 --max-time=3600
```

Stop the worker before switching databases or restoring data:

```powershell
herd processes:stop queue
php artisan queue:restart
```

The expected worker contract is `--queue=health,ai-processing,default --sleep=3 --tries=3
--backoff=10 --timeout=120 --max-time=3600`. Database `retry_after` must remain
greater than 120 seconds with a suitable margin; the project default is 180 seconds.
PDF parsing, metadata extraction, and SDG classification each use at most three
attempts with 10, 30, and 60-second backoff. Permanent stale-file, invalid-file,
or missing-prerequisite failures are failed immediately and do not advance the chain.

Do not start the Herd queue process while the site points to a preserved recovery
database.

## Ubuntu deployment

The reviewed unit is `deploy/systemd/rikms-queue.service`. It runs one worker as
`www-data`, loads `/etc/rikms/rikms.env`, restarts automatically, uses a private
temporary directory, and allows writes only to Laravel storage/cache paths.

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now rikms-queue.service
sudo systemctl reload rikms-queue.service
sudo systemctl status rikms-queue.service
journalctl -u rikms-queue.service --since today
```

Run a second worker only after observing queue latency and database/MongoDB capacity.
Use a second explicitly named unit with the same environment and command; do not run
multiple unmanaged shell workers. Keep the scheduler timer enabled separately so
queue monitoring and worker-heartbeat checks run every minute.

Operational requirements:

- `QUEUE_CONNECTION=database` for the current stack, or Redis only after its external
  readiness checks pass;
- `DB_QUEUE=default` and `DB_QUEUE_RETRY_AFTER=180`, or Redis equivalents;
- `QUEUE_FAILED_DRIVER=database-uuids`;
- `MONGODB_URI` must point to the intended result store;
- MongoDB idempotency-key indexes must be present and unique;
- monitor pending depth, oldest-job age, worker heartbeat, `failed_jobs`, MongoDB
  connectivity, and repeated `source_checksum_mismatch` diagnostics;
- deploy with `php artisan queue:restart` so workers load new code gracefully.

For an individually reviewed failed run, first correct the dependency or source-file
problem. Use `php artisan queue:failed` and `php artisan queue:retry <uuid>` only when
the failed payload still refers to the authoritative current PDF. Otherwise initiate a
new run through the authorized Agency Admin UI. Never bulk-retry, delete, transfer, or
process the nine preserved recovery-database jobs.
