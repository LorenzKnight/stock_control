# PR F dependency inventory

## Composer (composer.lock, exact)

- brick/math 0.14.1
- carbonphp/carbon-doctrine-types 3.2.1
- doctrine/inflector 2.1.1
- firebase/php-jwt v6.11.1
- guzzlehttp/guzzle 7.10.0
- guzzlehttp/promises 2.3.0
- guzzlehttp/psr7 2.8.0
- illuminate/collections v12.70.2
- illuminate/conditionable v12.70.2
- illuminate/contracts v12.70.2
- illuminate/macroable v12.70.2
- illuminate/pagination v12.70.2
- illuminate/reflection v12.70.2
- illuminate/support v12.70.2
- minishlink/web-push v9.0.3
- nesbot/carbon 3.15.1
- phpmailer/phpmailer v7.0.1
- psr/clock 1.0.0
- psr/container 2.0.2
- psr/http-client 1.0.3
- psr/http-factory 1.1.0
- psr/http-message 2.0
- psr/simple-cache 3.0.0
- ralouphie/getallheaders 3.0.3
- spomky-labs/base64url v2.0.4
- spomky-labs/pki-framework 1.4.0
- stripe/stripe-php v17.4.0
- symfony/clock v7.4.21
- symfony/deprecation-contracts v3.6.0
- symfony/http-foundation v7.4.23
- symfony/polyfill-mbstring v1.43.3
- symfony/polyfill-php83 v1.43.0
- symfony/polyfill-php84 v1.43.0
- symfony/polyfill-php85 v1.43.0
- symfony/polyfill-time v1.42.0
- symfony/translation v7.4.23
- symfony/translation-contracts v3.8.1
- voku/portable-ascii 2.1.1
- web-token/jwt-library 4.1.2
- webklex/php-imap 6.2.0

## Python
ai-sales-agent/requirements.txt: fastapi, uvicorn[standard], openai, pydantic, httpx — unpinned, no lockfile. Exact installed versions unavailable in this environment; pinning requires inventory from Lorenz Docker image and approval. No upgrades proposed.

## Node
public/node_modules tracked without bridge package.json; exact Express/ws/cors versions must be read from Lorenz host/Docker before proposing manifest. Removing tracked node_modules has deployment implications and is not done.

## Vulnerabilities F-03
Current Dependabot inventory unavailable with read-only token scope used here (permission blocker); last triage 2026-12-16: 10 deps, 1 critical proxy-addr, 5 high incl web-token/jwt-library and guzzlehttp/guzzle. Re-verify before production; separate remediation branch proposed.

## Update 2026-12-19 — inventory supplied by Lorenz

### Node (F-02)
Node.js 24.3.0, npm 11.7.0, express 5.1.0, ws 8.18.3, cors 2.8.5.
`public/package.json` now pins exact direct versions + engines; `public/package-lock.json`
root entry updated and cors/object-assign entries copied from the existing root lockfile
(same resolved/integrity, no upgrades). Tracked `public/node_modules` is NOT removed:
deployment may rely on it; removal requires a separate approved change after verifying
the production install step (`npm ci` in public/) and rollback. Note: cors was previously
only in the root manifest while `public/ws-server.js` requires it — now declared in public.

### Python (F-01)
`ai-sales-agent/requirements.txt` pins direct deps (fastapi 0.162.0, uvicorn[standard]
0.54.0, openai 3.37.0, pydantic 2.14.1, httpx 0.28.1) and references
`ai-sales-agent/constraints.txt` with Lorenz's full pip-freeze baseline (29 packages).
This is NOT a hash-verified lockfile: provenance/hashes and platform markers
(uvloop/httptools/watchfiles via uvicorn[standard]) must be verified before production.
No versions upgraded.

### Composer audit F-03 (separate remediation, not in PR F)
Lorenz ran `docker compose run --rm --no-deps composer audit --locked`:
95 advisories / 8 packages — spomky-labs/pki-framework 38, web-token/jwt-library 18,
guzzlehttp/guzzle 15, phpmailer/phpmailer 8, symfony/http-foundation 8,
guzzlehttp/psr7 5, nesbot/carbon 2, firebase/php-jwt 1. Composer itself outdated.
Production relevance: phpmailer (SMTP sending), guzzle/psr7 (HTTP), firebase/php-jwt +
web-token (auth tokens) are runtime-exposed; pki-framework likely transitive via
web-token. Proposed separate branch `security/composer-audit-remediation` (not created
here): update Composer tooling, then patched versions package-by-package with full
quality gate; flag phpmailer/guzzle/jwt as urgent hotfix candidates pending advisory
severity detail. No Composer dependencies modified in PR F. Production release remains
conditional on acceptable findings.

### Validation 2026-12-19 (F-R06/F-R07)
- `ai-sales-agent/Dockerfile` copies both `requirements.txt` and `constraints.txt`
  before `pip install` (previously the build failed: requirements references
  constraints). Clean-context pip install of the pinned set verified in an
  isolated venv (29 packages resolved exactly); a real `docker build` still
  needs Lorenz's Docker host (no Docker in the agent environment).
- `npm ci` in `public/` from the pinned lockfile verified clean (70 packages,
  no upgrades); tracked `node_modules` still not removed.
- Remaining before production: hash-verified Python lockfile + platform
  markers, Node/Python security audit (npm audit / pip-audit) with approval
  for any resulting upgrades, Composer remediation branch above.
