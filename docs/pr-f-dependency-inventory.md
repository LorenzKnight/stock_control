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
