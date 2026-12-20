#!/usr/bin/env bash
# Integration test for bin/migrate-database.sh against a real
# PostgreSQL. Bash 3.2 compatible (macOS /bin/bash). Invoke
# through bash (the snapshot push cannot preserve +x):
#
#   AI_SALES_PG_TESTS=1 \
#   AI_SALES_PG_HOST=127.0.0.1 AI_SALES_PG_PORT=5432 \
#   AI_SALES_PG_DB=allstockcontrol_test \
#   AI_SALES_PG_USER=postgres AI_SALES_PG_PASSWORD=... \
#   bash tests/Shell/migrate-database-test.sh
#
# DB_HOST/DB_PORT/DB_USER/DB_NAME/PGPASSWORD may be given
# instead of the AI_SALES_PG_* names. Safety guards mirror
# the PHP integration suite: explicit opt-in, database name
# exactly allstockcontrol_test, local/isolated host only,
# no fallback credentials. The script DROPS the AI Sales
# tables and schema_migrations in that test database,
# exercises the runner (status absent/connection failure,
# fresh apply, idempotency, checksum mismatch, rollback)
# and finally restores the dump schema. Never point it at
# a database with data you care about.

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
RUNNER="$ROOT_DIR/bin/migrate-database.sh"

DB_HOST="${DB_HOST:-${AI_SALES_PG_HOST:-}}"
DB_PORT="${DB_PORT:-${AI_SALES_PG_PORT:-}}"
DB_USER="${DB_USER:-${AI_SALES_PG_USER:-}}"
DB_NAME="${DB_NAME:-${AI_SALES_PG_DB:-}}"
PGPASSWORD="${PGPASSWORD:-${AI_SALES_PG_PASSWORD:-}}"
export DB_HOST DB_PORT DB_USER DB_NAME PGPASSWORD

fail() {
	echo "FAIL: $1" >&2
	exit 1
}

[[ "${AI_SALES_PG_TESTS:-}" == "1" ]] \
	|| fail "AI_SALES_PG_TESTS=1 is required."
[[ "$DB_NAME" == "allstockcontrol_test" ]] \
	|| fail "DB_NAME must be exactly allstockcontrol_test."
[[ -n "$DB_HOST" && -n "$DB_PORT" && -n "$DB_USER" && -n "$PGPASSWORD" ]] \
	|| fail "Host, port, user and password must be explicit."
case "$DB_HOST" in
	127.0.0.1|localhost|::1|postgres|postgres-db) ;;
	*) fail "Refusing non-local host: $DB_HOST" ;;
esac
command -v psql >/dev/null 2>&1 || fail "psql not found."

PSQL=(psql -h "$DB_HOST" -p "$DB_PORT" -w -U "$DB_USER" -d "$DB_NAME" -X -v ON_ERROR_STOP=1)

TEMP_TREES=""
cleanup() {
	local status=$?
	local tree
	for tree in $TEMP_TREES; do
		rm -rf "$tree"
	done
	# Restore the dump schema whatever happened above.
	"${PSQL[@]}" -q -c "DROP TABLE IF EXISTS schema_migrations, runner_rollback_probe CASCADE" >/dev/null 2>&1 || true
	"${PSQL[@]}" -q -c "DROP TABLE IF EXISTS sales_ai_draft_jobs, sales_message_reads, sales_messages, sales_activities, sales_conversations, sales_leads, sales_contacts, sales_companies CASCADE" >/dev/null 2>&1 || true
	"${PSQL[@]}" -q -f "$ROOT_DIR/.conf/postgresql/postgresql-dump.sql" >/dev/null 2>&1 || true
	exit "$status"
}
trap cleanup EXIT

make_tree() {
	# $1: tamper migration (0/1), $2: failing 002 (0/1)
	local tree
	tree="$(mktemp -d)"
	TEMP_TREES="$TEMP_TREES $tree"
	mkdir -p "$tree/bin" "$tree/.conf/postgresql/migrations"
	cp "$RUNNER" "$tree/bin/migrate-database.sh"
	cp "$ROOT_DIR/.conf/postgresql/migrations/001_ai_sales_p1.sql" \
		"$tree/.conf/postgresql/migrations/001_ai_sales_p1.sql"
	if [[ "$1" == "1" ]]; then
		printf '\n-- tampered after apply\n' \
			>> "$tree/.conf/postgresql/migrations/001_ai_sales_p1.sql"
	fi
	if [[ "$2" == "1" ]]; then
		printf 'CREATE TABLE runner_rollback_probe (id INTEGER);\nSELECT 1 / 0;\n' \
			> "$tree/.conf/postgresql/migrations/002_runner_rollback_probe.sql"
	fi
	MAKE_TREE_RESULT="$tree/bin/migrate-database.sh"
}

assert_contains() {
	case "$2" in
		*"$1"*) ;;
		*) fail "expected output to contain: $1 -- got: $2" ;;
	esac
}

assert_not_contains() {
	case "$2" in
		*"$1"*) fail "expected output NOT to contain: $1 -- got: $2" ;;
		*) ;;
	esac
}

# Fresh state: minimal core users table if the test
# database is completely empty; AI Sales tables and
# schema_migrations dropped.
"${PSQL[@]}" -q -c "CREATE TABLE IF NOT EXISTS users (user_id SERIAL PRIMARY KEY, name VARCHAR(255))"
"${PSQL[@]}" -q -c "DROP TABLE IF EXISTS schema_migrations, runner_rollback_probe CASCADE"
"${PSQL[@]}" -q -c "DROP TABLE IF EXISTS sales_ai_draft_jobs, sales_message_reads, sales_messages, sales_activities, sales_conversations, sales_leads, sales_contacts, sales_companies CASCADE"

echo "== --status with absent schema_migrations: PENDING + note"
output="$(bash "$RUNNER" native --status)"
assert_contains "PENDING  001_ai_sales_p1.sql" "$output"
assert_contains "schema_migrations table does not exist" "$output"
exists="$("${PSQL[@]}" -At -c "SELECT to_regclass('public.schema_migrations') IS NULL")"
[[ "$exists" == "t" ]] || fail "--status created schema_migrations."

echo "== --status with connection failure: nonzero, no PENDING"
if output="$(DB_PORT=55999 bash "$RUNNER" native --status 2>&1)"; then
	fail "--status against a dead port must exit nonzero."
fi
assert_contains "ERROR: could not query database" "$output"
assert_not_contains "PENDING" "$output"

echo "== fresh apply"
output="$(bash "$RUNNER" native)"
assert_contains "Applying migration: 001_ai_sales_p1.sql" "$output"
count="$("${PSQL[@]}" -At -c "SELECT count(*) FROM schema_migrations WHERE version = '001_ai_sales_p1.sql' AND length(checksum) = 64")"
[[ "$count" == "1" ]] || fail "schema_migrations row/checksum missing."
exists="$("${PSQL[@]}" -At -c "SELECT to_regclass('public.sales_ai_draft_jobs') IS NOT NULL")"
[[ "$exists" == "t" ]] || fail "sales_ai_draft_jobs missing after apply."

echo "== idempotent re-run + APPLIED status"
output="$(bash "$RUNNER" native)"
assert_contains "Already applied: 001_ai_sales_p1.sql" "$output"
output="$(bash "$RUNNER" native --status)"
assert_contains "APPLIED  001_ai_sales_p1.sql" "$output"

echo "== checksum mismatch aborts"
make_tree 1 0
tampered="$MAKE_TREE_RESULT"
if output="$(bash "$tampered" native 2>&1)"; then
	fail "Checksum mismatch must exit nonzero."
fi
assert_contains "different checksum" "$output"

echo "== failing migration rolls back completely"
make_tree 0 1
failing="$MAKE_TREE_RESULT"
if output="$(bash "$failing" native 2>&1)"; then
	fail "Failing migration must exit nonzero."
fi
exists="$("${PSQL[@]}" -At -c "SELECT to_regclass('public.runner_rollback_probe') IS NULL")"
[[ "$exists" == "t" ]] || fail "Rollback left runner_rollback_probe behind."
count="$("${PSQL[@]}" -At -c "SELECT count(*) FROM schema_migrations WHERE version LIKE '002_%'")"
[[ "$count" == "0" ]] || fail "Rollback left a 002 schema_migrations row."

echo "PASS: migrate-database.sh runner integration test"
