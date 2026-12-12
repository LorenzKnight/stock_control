#!/bin/bash
set -e
cd "$(dirname "$0")/.."
echo "== PHP syntax =="
find public/logic/AiSales tests bin -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null && echo OK
echo "== PHPUnit =="
vendor/bin/phpunit 2>&1 | tail -3
echo "== PostgreSQL integration =="
AI_SALES_PG_TESTS=1 AI_SALES_PG_HOST=127.0.0.1 AI_SALES_PG_PORT=55432 \
AI_SALES_PG_DB=allstockcontrol_test AI_SALES_PG_USER=postgres AI_SALES_PG_PASSWORD=test \
php -d date.timezone=UTC vendor/bin/phpunit --configuration phpunit.integration.xml 2>&1 | tail -3
echo "== PHPStan =="
vendor/bin/phpstan analyse --no-progress 2>&1 | tail -3
echo "== diff check =="
git diff --check 2>/dev/null || echo "sin repo git local (descarga tarball)"
