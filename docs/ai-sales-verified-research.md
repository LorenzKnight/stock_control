# AI Sales — Verified company research (Phase 1, PHP/DB/UI)

## Workflow time budget

One synchronous research request (research → qualification →
contacts → outreach) runs under a single global budget
(`AiSalesWorkflowBudget`), coherent across browser, PHP and the
Python agent:

| Stage | Cap | Minimum slice |
| --- | --- | --- |
| Research | 32s (Python bounds itself to ≤ 28s; +4s transport slack, hard cap even if a caller asks for more) | — |
| Qualification | 10s | 5s |
| Contacts | 12s | 6s |
| Outreach | 10s | 5s |
| **Overall endpoint deadline** | **52s** (2s of it reserved for persistence/response) | |

Every downstream stage only receives a slice of the time
actually left before the 52s deadline. A stage whose minimum
slice no longer fits is **deferred**: it is not started, its
persisted status is left untouched (never marked `FAILED` for
running out of budget) and it can be retried through its own
endpoint. The same applies when a stage exhausts its allocated
slice (`AiSalesAgentTimeoutException`): the previous
qualification/contact status is restored. Deferred stages are
reported in the response as `data.deferred_stages` and the UI
tells the user they were deferred, not failed. Client methods
(`researchCompany`, `qualifyCompany`, `findCompanyContacts`,
`generateFirstOutreach`, `generateReply`, `discoverCompanies`)
accept an optional timeout; the standalone qualify/contacts
endpoints keep their legacy defaults.

## Research response contract

`AiSalesAgentClient::researchCompany()` validates and normalizes the
agent response before anything is persisted. The response is untrusted
external data. The request payload carries the company's current
`verified_name`, `business_activity`, `identity_source`,
`manually_verified_fields` and persisted `identity_fields`.

| Field | Type | Notes |
| --- | --- | --- |
| `status` / `outcome` | `COMPLETED` \| `INSUFFICIENT_EVIDENCE` | Either key accepted; both are returned. Missing outcome with a summary is treated as legacy `COMPLETED`; any other value is rejected. |
| `summary` | string \| null | Required for `COMPLETED`, nullable for `INSUFFICIENT_EVIDENCE`. |
| `description` | string \| null | |
| `verified_name` | string \| null | Identity name backed by evidence. |
| `country`, `city`, `industry` | string \| null | Also accepted as `verified_country`, `verified_city`, `verified_industry`. |
| `country_code` | string \| null | Also accepted as `verified_country_code` (alias applied **before** normalization). Normalized to upper case; values that are not 2–3 letters are dropped to null. |
| `business_activity` | string \| null | Also accepted as `verified_activity` / `verified_business_activity`. |
| `language` | string \| null | Also accepted as `verified_language`; normalized to lower case. |
| `inventory_context` | string \| null | |
| `sources` | string[] | Only `http`/`https` URLs are kept (string entries or `{url}`/`{source_url}` objects), deduplicated, max 50. Derived from evidence URLs when absent. |
| `claims` | object[] | Normalized to `{field, text, status, source_indexes, source_urls, source_url}` — **every** source index/URL is preserved (unsafe URLs dropped), `source_url` mirrors the first. `status` is `verified` \| `inferred` \| `unknown`. Aliases: `value`/`claim`/`statement` for text, `confidence`/`level`/`verification` for status. Max 100. |
| `unknowns` | string[] | Deduplicated, max 100. |
| `evidence` | object[] | Normalized to `{index, url, source_type, title, page_kind, retrieved, corroborated, field, text, source_url, domain}`. The agent's `index` is preserved (list position for legacy entries); `retrieved` keeps a boolean or timestamp string, `corroborated` a boolean or null. Max 100. |
| `identity_fields` | object[] | One entry per identity column (`verified_name`, `country`, `country_code`, `city`, `industry`, `business_activity`, `language`, `description`): `{field, value, state, strength, source_indexes, source_urls}` with `state` ∈ `unknown`\|`inferred`\|`verified` and `strength` ∈ `manual`\|`official`\|`external`\|`inferred`\|`unknown`. Legacy payloads without it get it synthesized from the flat fields. An external claim of `manual` strength is downgraded to `official` — only the manual correction endpoint mints manual evidence. |
| `verified_*` mirrors | string \| null | `verified_country`, `verified_country_code`, `verified_city`, `verified_industry`, `verified_activity`, `verified_business_activity`, `verified_language` mirror the canonical fields in the normalized response. |
| `model` | string \| null | Model that produced the research. |

## Persistence rules (`SalesCompanyService::completeResearch`)

Identity is resolved **per field**, comparing the persisted
`research_evidence.identity_fields` state/strength against the
incoming one (state first, then strength; manual is strongest):

- `COMPLETED`: stores the resolved identity, summary, inventory
  context, sources, evidence JSON
  (`{claims, unknowns, evidence, identity_fields}`), model and
  `identity_source` (`MANUAL` \| `VERIFIED` \| `INFERRED`).
  - Fields in `manually_verified_fields` are never overwritten.
  - A field whose persisted evidence is stronger than the
    incoming one is protected individually — even when the new
    research did verify a name (e.g. an official-source country
    survives an inferred country in a later research).
  - Equal or stronger incoming evidence updates the field;
    null/unknown incoming values never erase existing data.
  - The resolved per-field state/strength is persisted back
    into `research_evidence.identity_fields`, so
    unknown/inferred/verified stay distinguishable.
- `INSUFFICIENT_EVIDENCE`: previous verified evidence is never
  discarded. Prior claims/unknowns/evidence/identity_fields,
  sources, summary, identity, model, scores and contacts stay
  untouched, and the new attempt is stored separately under
  `research_evidence.latest_attempt`
  (`{outcome, claims, unknowns, evidence, identity_fields,
  sources, model, attempted_at}`) for the UI to show alongside.
  Only when there is no previous verified evidence does the
  attempt become the top-level evidence (legacy behavior). The
  research endpoint does not start the
  qualification/contact/lead/outreach chain;
  `qualify_sales_company.php` already refuses companies whose
  `research_status` is not `COMPLETED`.

## Manual identity correction

`SalesCompanyService::correctIdentityManually()` +
`POST public/api/correct_sales_company_identity.php`
(authenticated `root_access` or `system_admin`, same pattern as
the research endpoint; rejected while research is in flight):

```json
{ "sales_company_id": 78, "fields": { "city": "La Vega", "country_code": "DO" } }
```

Each field is validated (identity-field whitelist, column
lengths, `country_code` 2–3 letters, `language` code format,
non-empty), stored in its column, added to
`manually_verified_fields`, marked `verified`/`manual` in
`identity_fields`, and `identity_source` becomes `MANUAL`.
Prior claims, evidence and any `latest_attempt` are preserved.
The research card shows a correction form (existing card design;
new strings go through `mini_language_switcher.php` en/es/sv and
are exposed by `get_sales_companies.php` translations).

## PostgreSQL changes

No schema change in this correction round: `identity_fields`
and `latest_attempt` live inside the existing
`research_evidence` JSONB, so migration 003 and the dump are
untouched (checksum preserved).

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
that reads or writes the new columns. Integration coverage:
`testMigration003UpgradesExistingCompaniesAndConvergesWithDump`
(existing pre-003 table → migration → dump-convergent columns,
types, defaults and constraints, idempotent re-run) plus the
runner fresh-apply/checksum tests.

## UI

The company research card renders an `INSUFFICIENT EVIDENCE` state
(previous summary, previous verified claims/evidence/identity
fields kept visible, latest attempt unknowns shown separately,
retry button), per-field identity state/strength badges with
source links, verified/inferred/unknown claim groups with
**all** claim source links, evidence entries with
title/source-type/page-kind/corroborated metadata, source links
labelled by domain, and the manual identity correction form.
All research text is HTML-escaped and only `http`/`https`
source URLs become links.
