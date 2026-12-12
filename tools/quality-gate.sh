#!/bin/bash
# Quality gate local de AllStockControl.
# Requisitos: PHP 8.3+, Composer (vendor/ instalado), PostgreSQL de
# pruebas dedicado. Configuración PostgreSQL por entorno:
#   AI_SALES_PG_HOST (def. 127.0.0.1), AI_SALES_PG_PORT (def. 55432),
#   AI_SALES_PG_DB (debe ser allstockcontrol_test),
#   AI_SALES_PG_USER, AI_SALES_PG_PASSWORD.
# Falla de manera segura: cualquier validación fallida => exit != 0.
set -euo pipefail
cd "$(dirname "$0")/.."

echo "== PHP syntax =="
# Mismo alcance que el workflow oficial de CI.
find public/logic tests bin public/api -name '*.php' -print0 \
  | xargs -0 -n1 php -l >/dev/null
echo OK

echo "== PHPUnit =="
vendor/bin/phpunit

echo "== PostgreSQL integration =="
AI_SALES_PG_TESTS=1 \
AI_SALES_PG_HOST="${AI_SALES_PG_HOST:-127.0.0.1}" \
AI_SALES_PG_PORT="${AI_SALES_PG_PORT:-55432}" \
AI_SALES_PG_DB="${AI_SALES_PG_DB:-allstockcontrol_test}" \
AI_SALES_PG_USER="${AI_SALES_PG_USER:?Define AI_SALES_PG_USER}" \
AI_SALES_PG_PASSWORD="${AI_SALES_PG_PASSWORD:?Define AI_SALES_PG_PASSWORD}" \
php -d date.timezone=UTC vendor/bin/phpunit \
  --configuration phpunit.integration.xml

echo "== PHPStan =="
vendor/bin/phpstan analyse --no-progress

echo "== diff check =="
if git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  git diff --check
  git diff --cached --check
elif [ "${QUALITY_GATE_PARTIAL:-}" = "1" ]; then
  echo "Validación parcial (tarball): diff check omitido."
  echo "Quality gate parcial OK (NO completo)"
  exit 0
else
  echo "ERROR: sin repositorio Git; quality gate incompleto." >&2
  echo "Usa QUALITY_GATE_PARTIAL=1 solo para tarballs." >&2
  exit 1
fi
echo "Quality gate OK"
