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

Disconnecting or refreshing does not cancel a job. Before
queueing, the browser verifies the authenticated user
(`GET get_sales_research_status.php?current_user=1`) and
saves its per-company state (job id, idempotency key,
owning user id) in `sessionStorage` bound to that user
*before* the enqueue POST, which also carries
`expected_user_id` for a server-side comparison with the
session user (never trusted as identity). A lost 202 is
therefore only ever resubmitted by the same account, with
the same idempotency key; after a logout/login as someone
else the saved state is cleared without resubmitting,
polling or showing it, and unbound legacy state is never
resubmitted either. The browser resumes polling after
refresh and can also recover the caller's latest job for a
company (`?sales_company_id=`) when browser state was
cleared. Status reads are scoped to the owning user
(root_access/system_admin gate plus owner check): another
account's job is a plain 404 with no status or diagnostics
leaked.

## Job lifecycle

Jobs live in `sales_research_jobs` (migration
`004_ai_sales_research_jobs.sql`, convergent dump):

| Status | Meaning |
| --- | --- |
| `PENDING` | Queued, or waiting for the next retry (`next_attempt_at`) |
| `PROCESSING` | Claimed by a worker (`claim_token` set) |
| `COMPLETED` | Finished; `outcome` is `COMPLETED` or `INSUFFICIENT_EVIDENCE` |
| `FAILED` | Terminal failure after retries, or a definitive error |

A genuine `INSUFFICIENT_EVIDENCE` is a valid completed
outcome, not a failure: it is not retried, previous
verified evidence stays visible, and the attempt (with
diagnostics) is stored under
`research_evidence.latest_attempt` as before. An
insufficient outcome whose diagnostics classify it as
transient (`diagnostics.retryable: true`, see Diagnostics)
is not finalized as insufficient: it is recorded as a
retryable attempt failure, the company keeps its pre-run
status/evidence, and the job retries with the diagnostics
preserved on the job (terminal `FAILED` at the attempt
cap). The synchronous workflow is unchanged: it still
completes insufficient outcomes immediately and only
preserves the classification in the stored diagnostics.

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
- **Retries** — provider/timeout failures and transient
  insufficient outcomes (`diagnostics.retryable: true`)
  retry with backoff (60s, 120s) up to 3 attempts;
  definitive errors (invalid company, non-retryable HTTP
  4xx, `diagnostics.retryable: false`) fail/complete at
  once without retry.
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
  `AiSalesAgentRequestException`; exception messages never
  carry response bodies or credentials.

`diagnostics.retryable` (boolean), `failure_class`
(`genuine_insufficient_evidence` | `permanent` |
`transient`) and `failure_code` are the agent's explicit
classification, required on every research response
(mirrored at the response top level) and on HTTP error
diagnostics: transient/`true` when a transient cause
(timeout, budget exhaustion, unreachable official site,
search/provider failure) prevented a genuine verdict,
genuine/permanent/`false` when the evidence was actually
evaluated and found insufficient (no/weak/conflicting
evidence, robots/SSRF/content rejections, analysis
rejected), a deterministic blocker applies, or the
research completed. Under `async_research` a transient
failure may arrive as a retryable HTTP error carrying
these diagnostics instead of a 200 insufficient outcome;
both paths retry the job with diagnostics preserved. PHP
preserves the classification verbatim (non-boolean
`retryable` and unknown classes/codes are dropped, never
coerced), the async processor and
`AiSalesAgentRequestException::isRetryable()` treat it as
authoritative in both directions, and the UI does not
render it as display text. Older agents without the field
fall back to a narrow inference: unambiguous timeout/
budget codes retry, transient source failures retry only
when zero evidence was accepted, and everything else is
treated as genuine (no retry). Without an explicit field
the HTTP class decides error retryability (408/429/5xx
retryable, other 4xx definitive).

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
