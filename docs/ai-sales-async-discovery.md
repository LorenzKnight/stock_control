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
