# AI Sales asynchronous prospect discovery

Discovery is queued in PostgreSQL (`sales_discovery_jobs`). The browser receives HTTP 202 and polls `get_sales_discovery_status.php` every three seconds; disconnecting does not cancel the job.

## Worker

Local/one cycle:

```bash
php bin/process-sales-discovery-jobs.php --limit=10
```

Production: run the same command from a dedicated PM2/cron worker every minute, separate from `process-sales-inbox.php`, so discovery (up to the existing provider budget) cannot block mailbox/draft processing. The script has its own non-blocking lock. Apply migration `002_ai_sales_discovery_jobs.sql` before deploying code that enqueues jobs, then restart/reload PHP as required by the deployment process. No Nginx timeout change is required.

## Rollback

Stop the discovery worker and roll back application code. The additive table can remain; do not drop it during rollback because queued/completed results and audit state would be lost. Jobs left PENDING/PROCESSING become inert until the worker returns; abandoned PROCESSING jobs are recovered by the worker after the stale threshold.

## End-to-end check (>60 s, client disconnects)

Against the guarded isolated test database, with the schema dump applied:

```bash
AI_SALES_PG_TESTS=1 AI_SALES_PG_HOST=127.0.0.1 \
AI_SALES_PG_PORT=55432 AI_SALES_PG_DB=allstockcontrol_test \
AI_SALES_PG_USER=postgres AI_SALES_PG_PASSWORD=test \
php tests/E2e/discovery-over-60s.php
```

The enqueue returns immediately, a separate worker process runs a 65-second
simulated (fake) provider call, and the initiating process only polls the
durable job afterwards. This verifies the PostgreSQL job/worker/result
path only: it does not exercise actual browser HTTP requests, the
enqueue/status endpoints, or external search/AI providers. Set
`DISCOVERY_E2E_DELAY_SECONDS` to shorten it locally.
