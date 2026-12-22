# AI Sales asynchronous research-only re-run/retry

Re-running or retrying research for an existing prospect
(COMPLETED, FAILED or INSUFFICIENT_EVIDENCE) is asynchronous
and research-only. The synchronous initial workflow
(`research_sales_company.php`: research → qualification →
contacts → lead → outreach inside the 52s budget) is
unchanged; a prospect whose first research has not run yet
(PENDING) still starts there and the async endpoint rejects
it with 409.

```
Browser ──POST rerun_sales_company_research.php──▶ HTTP 202 {job_id, status, ...}
        ──GET  get_sales_research_status.php─────▶ poll every 3s
Worker  ──bin/process-sales-research-jobs.php─────▶ claim → agent → finalize
```

Disconnecting or refreshing does not cancel a job. The
browser keeps per-company state (job id, idempotency key,
owning user id) in `sessionStorage`, resumes polling after
refresh, resubmits a lost 202 with the same idempotency
key, and can also recover the caller's latest job for a
company (`?sales_company_id=`) when browser state was
cleared. Status reads are scoped to the owning user
(root_access/system_admin gate plus owner check): another
account's job is a plain 404 with no status or diagnostics
leaked, and saved state from another account is cleared.

## Job lifecycle

Jobs live in `sales_research_jobs` (migration
`004_ai_sales_research_jobs.sql`, convergent dump):

| Status | Meaning |
| --- | --- |
| `PENDING` | Queued, or waiting for the next retry (`next_attempt_at`) |
| `PROCESSING` | Claimed by a worker (`claim_token` set) |
| `COMPLETED` | Finished; `outcome` is `COMPLETED` or `INSUFFICIENT_EVIDENCE` |
| `FAILED` | Terminal failure after retries, or a definitive error |

`INSUFFICIENT_EVIDENCE` is a valid completed outcome, not
a failure: it is never retried automatically, previous
verified evidence stays visible, and the attempt (with
diagnostics) is stored under
`research_evidence.latest_attempt` as before.

Guarantees, following the discovery-job pattern:

- **Idempotency** — `UNIQUE (user_id, request_key)`;
  replaying a key with the same payload returns the same
  job, a different payload is 409.
- **One active job per company** across all users (partial
  unique index). A duplicate request from the owner returns
  the active job; from another user it is a generic 409
  that leaks no job id or owner.
- **Atomic claims + fencing** — `claimNext` uses
  `FOR UPDATE SKIP LOCKED`. Claiming also stamps
  `sales_companies.research_claim_token`; finalization,
  failure recording and status restoration re-verify the
  job and company tokens under row locks in one short
  transaction. A stale worker that lost its claim persists
  nothing. No transaction is open during the agent call.
- **Busy company** — a fresh synchronous research or
  QUALIFYING/SEARCHING downstream stage defers the job by
  30s without consuming an attempt. A RESEARCHING company
  older than 180s is an abandoned run and may be claimed
  again (crash recovery).
- **Retries** — provider/timeout failures retry with
  backoff (60s, 120s) up to 3 attempts; definitive errors
  (invalid company, non-retryable HTTP 4xx) fail at once.
  Between attempts and on terminal failure the company's
  pre-run `research_status` is restored, so historical
  evidence, manual identity, scores, contacts, leads,
  conversations and messages stay visible and untouched.
  Qualification/contacts/leads/outreach are never started.
- **Abandoned jobs** — a PROCESSING claim older than 180s
  (worker timeout is 100s) is recovered by the next worker
  run: company status restored, attempt counted, job
  requeued or failed, old token fenced out.

## Agent contract

The worker calls `research-company` with
`execution_profile: "async_research"` and a 100s PHP
timeout (Python bounds itself to ≤ 90s under that profile,
plus transport slack). The synchronous profile sends no
`execution_profile` and keeps its 32s cap.
`AiSalesAgentClient::researchCompany($company, $timeout,
$executionProfile)` is the reusable interface; unknown
profiles are rejected.

## Diagnostics

The agent's structured `diagnostics` object (execution
profile, budgets, elapsed times, retrieved/accepted/
rejected counts, per-stage summaries and per-event
`{stage, status, code, ...}` entries) is sanitized by
`SalesResearchDiagnostics` — bounded depth/entries/string
length, secret-looking keys dropped, bearer/`key=value`
secrets redacted — and preserved through PHP → PostgreSQL
→ UI:

- `sales_research_jobs.diagnostics` (JSONB) for the job,
  including worker-side failure reasons;
- `sales_companies.research_evidence.diagnostics` for a
  completed run and `latest_attempt.diagnostics` for an
  insufficient attempt;
- the research card renders understandable reasons
  (`{code, message}`; failed/timeout/rejected diagnostic
  events are mapped to human messages, unknown codes are
  humanized with their stage) plus counters and stage
  summaries. An insufficient outcome always carries at
  least the insufficient-evidence reason, even if the agent
  sent no diagnostics. HTTP error bodies with diagnostics
  are preserved the same way via
  `AiSalesAgentRequestException` (408/429/5xx retryable,
  other 4xx definitive); exception messages never carry
  response bodies or credentials.

New UI strings go through `mini_language_switcher.php`
(en/es/sv) and are exposed by `get_sales_companies.php`
translations, like the existing research strings.

## Worker

Local/one cycle:

```bash
php bin/process-sales-research-jobs.php --limit=10
```

Production: run the same command from a dedicated
PM2/cron worker every minute, separate from the discovery
and inbox workers, so a research run (up to 100s) cannot
block them. The script has its own non-blocking lock;
PostgreSQL claiming makes overlapping workers safe anyway.
Apply migration `004_ai_sales_research_jobs.sql` before
deploying code that enqueues jobs, then restart/reload PHP
as required by the deployment process. No Nginx timeout
change is required (enqueue/status are short requests).

## PostgreSQL changes

Migration `.conf/postgresql/migrations/004_ai_sales_research_jobs.sql`
(additive, applied by the existing runner; no down
migration) and the convergent
`.conf/postgresql/postgresql-dump.sql` for new databases:

- New table `sales_research_jobs` (columns documented in
  the migration header) with `UNIQUE (user_id,
  request_key)`, checks tying `outcome` to COMPLETED and
  `claim_token` to PROCESSING, a partial unique index for
  one active job per company, and pending/processing/
  user-company indexes.
- `sales_companies.research_claim_token VARCHAR(64) NULL`
  fencing token for the async worker currently researching
  the company (cleared on finalize/restore and by the
  synchronous claim).

No table or column is dropped and no existing row is
rewritten.

## Rollback

Stop the research worker and roll back application code.
The additive table and column can remain; do not drop them
during rollback because queued/completed jobs, diagnostics
and audit state would be lost. Jobs left PENDING/PROCESSING
become inert until the worker returns; abandoned
PROCESSING jobs are recovered after the stale threshold.
Companies left RESEARCHING by a stopped worker are
claimable again after the stale threshold (180s async /
5 minutes synchronous claim).
