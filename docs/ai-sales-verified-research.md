# AI Sales — Verified company research (Phase 1, PHP/DB/UI)

## Research response contract

`AiSalesAgentClient::researchCompany()` validates and normalizes the
agent response before anything is persisted. The response is untrusted
external data.

| Field | Type | Notes |
| --- | --- | --- |
| `status` / `outcome` | `COMPLETED` \| `INSUFFICIENT_EVIDENCE` | Either key accepted; both are returned. Missing outcome with a summary is treated as legacy `COMPLETED`; any other value is rejected. |
| `summary` | string \| null | Required for `COMPLETED`, nullable for `INSUFFICIENT_EVIDENCE`. |
| `description` | string \| null | |
| `verified_name` | string \| null | Identity name backed by evidence. |
| `country`, `city`, `industry` | string \| null | |
| `country_code` | string \| null | Normalized to upper case; values that are not 2–3 letters are dropped to null. |
| `business_activity` | string \| null | What the company actually does. |
| `language` | string \| null | Normalized to lower case. |
| `inventory_context` | string \| null | |
| `sources` | string[] | Only `http`/`https` URLs are kept (string entries or `{url}`/`{source_url}` objects), deduplicated, max 50. |
| `claims` | object[] | Normalized to `{field, text, status, source_url}` with `status` one of `verified`, `inferred`, `unknown`. Aliases accepted: `value`/`claim`/`statement` for text, `confidence`/`level`/`verification` for status. Max 100. |
| `unknowns` | string[] | Deduplicated, max 100. |
| `evidence` | object[] | Normalized to `{field, text, source_url, domain}`; `domain` is derived from the source URL host. Max 100. |
| `model` | string \| null | Model that produced the research. |

The request payload also carries the company's current `verified_name`,
`business_activity`, `identity_source` and `manually_verified_fields`
so the agent knows which identity data a human already verified.

## Persistence rules (`SalesCompanyService::completeResearch`)

- `COMPLETED`: stores verified identity (`verified_name`, `country`,
  `country_code`, `city`, `industry`, `business_activity`, `language`,
  `description`), summary, inventory context, sources, evidence JSON
  (`{claims, unknowns, evidence}`), model and `identity_source`
  (`MANUAL` \| `VERIFIED` \| `INFERRED`).
  - Fields listed in `manually_verified_fields` are never overwritten
    by research.
  - If the company already has a `verified_name` and the new research
    could not verify one, the existing identity fields are preserved
    (weaker external data does not replace a verified identity); the
    new summary/evidence are still stored.
  - Null research values never erase existing data.
- `INSUFFICIENT_EVIDENCE`: only `research_status`, `research_evidence`,
  `research_model` and `updated_at` are written. The prior summary,
  identity, qualification scores and contacts are preserved, and the
  research endpoint does not start the qualification / contact / lead /
  outreach chain. `qualify_sales_company.php` already refuses companies
  whose `research_status` is not `COMPLETED`.

## PostgreSQL changes

Migration `.conf/postgresql/migrations/003_ai_sales_verified_research.sql`
(additive, applied by the existing runner; no down migration) and the
convergent `.conf/postgresql/postgresql-dump.sql` for new databases:

```sql
ALTER TABLE sales_companies
	ADD COLUMN IF NOT EXISTS verified_name VARCHAR(255) NULL,
	ADD COLUMN IF NOT EXISTS business_activity TEXT NULL,
	ADD COLUMN IF NOT EXISTS research_evidence JSONB NULL,
	ADD COLUMN IF NOT EXISTS research_model VARCHAR(255) NULL,
	ADD COLUMN IF NOT EXISTS identity_source VARCHAR(20) NULL,
	ADD COLUMN IF NOT EXISTS manually_verified_fields JSONB
		NOT NULL DEFAULT '[]'::jsonb;

ALTER TABLE sales_companies
	ALTER COLUMN research_status TYPE VARCHAR(30);
-- plus CHECK constraints:
--   chk_sales_companies_identity_source
--     (identity_source IN ('MANUAL', 'VERIFIED', 'INFERRED'))
--   chk_sales_companies_manually_verified_fields
--     (jsonb_typeof(manually_verified_fields) = 'array')
```

`research_status` is widened from `VARCHAR(20)` to `VARCHAR(30)` so it
can hold `INSUFFICIENT_EVIDENCE`. No table or column is dropped and no
existing row is rewritten. Apply the migration before deploying code
that reads or writes the new columns.

## UI

The company research card renders an `INSUFFICIENT EVIDENCE` state
(with the previous summary kept visible, claims/unknowns and a retry
button), verified/inferred/unknown claim groups, and source links
labelled by domain. All research text is HTML-escaped and only
`http`/`https` source URLs become links.
