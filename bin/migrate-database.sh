#!/usr/bin/env bash
# Automated PostgreSQL migrations for AllStockControl (PR G).
#
# Origin: feature/database-migrations commit
# 232e3247d3be081b0ec2e11bf5b3cce2e971184e, hardened for
# production readiness. Invoke through bash (the snapshot push
# cannot preserve the executable bit):
#
#   bash bin/migrate-database.sh docker   # docker compose service
#   bash bin/migrate-database.sh native   # psql on this host
#   bash bin/migrate-database.sh docker --status
#   bash bin/migrate-database.sh native --status
#
# Compatible with Bash 3.2 (macOS /bin/bash): no associative
# arrays or other Bash 4+ constructs are used.
#
# --status is read-only and distinguishes a database
# connection/query failure (error shown, nonzero exit) from
# an absent schema_migrations table (all migrations PENDING,
# with an explanatory note, exit 0).
#
# Environment (native mode; docker mode uses the compose service):
#   DB_HOST (default 127.0.0.1), DB_PORT (default 5432),
#   DB_USER (default admin), DB_NAME (default stock_control_db).
#   PGPASSWORD / PGSSLMODE are passed through to psql by libpq and
#   are never printed by this script. Prefer ~/.pgpass or a
#   secret manager over exporting PGPASSWORD in shell history.
#
# Guarantees:
#   - Migrations run in lexical filename order, each in its own
#     transaction together with its schema_migrations row, so a
#     failure rolls that migration back completely and stops.
#   - A session advisory lock serializes concurrent runners.
#   - An already-applied migration whose file checksum changed
#     aborts the run instead of silently diverging.
#   - Re-running with nothing pending is a no-op (idempotent).
#   - No down migrations: rollback is code rollback (additive
#     schema) or restore from a verified backup. See
#     docs/ai-sales-production-readiness.md.

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIGRATIONS_DIR="$ROOT_DIR/.conf/postgresql/migrations"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_USER="${DB_USER:-admin}"
DB_NAME="${DB_NAME:-stock_control_db}"

MODE="${1:-docker}"
ACTION="${2:-apply}"

case "$ACTION" in
	apply|--status) ;;
	*)
		echo "Invalid action: $ACTION (expected --status or nothing)" >&2
		exit 1
		;;
esac

case "$MODE" in
	docker)
		PSQL=(
			docker compose
			--project-directory "$ROOT_DIR"
			exec -T postgres-db
			psql -U "$DB_USER" -d "$DB_NAME"
		)
		;;
	native)
		PSQL=(
			psql -h "$DB_HOST" -p "$DB_PORT"
			-w
			-U "$DB_USER"
			-d "$DB_NAME"
		)
		;;
	*)
		echo "Invalid mode: $MODE (expected docker or native)" >&2
		exit 1
		;;
esac

if [[ ! -d "$MIGRATIONS_DIR" ]]; then
	echo "Migrations directory not found: $MIGRATIONS_DIR" >&2
	exit 1
fi

shopt -s nullglob
MIGRATION_FILES=("$MIGRATIONS_DIR"/*.sql)
if [[ ${#MIGRATION_FILES[@]} -eq 0 ]]; then
	echo "No migrations found in $MIGRATIONS_DIR" >&2
	exit 1
fi

# Validate filenames and reject duplicate numeric prefixes before
# touching the database.
# Bash 3.2 has no associative arrays: keep seen prefixes in
# a space-delimited string (prefixes are digits only).
SEEN_PREFIXES=" "
for file in "${MIGRATION_FILES[@]}"; do
	version="$(basename "$file")"
	if [[ ! "$version" =~ ^([0-9]+)_[a-zA-Z0-9_]+\.sql$ ]]; then
		echo "Invalid migration filename: $version" >&2
		exit 1
	fi
	prefix="${BASH_REMATCH[1]}"
	case "$SEEN_PREFIXES" in
		*" $prefix "*)
			echo "Duplicate migration prefix: $prefix" >&2
			exit 1
			;;
	esac
	SEEN_PREFIXES="$SEEN_PREFIXES$prefix "
done

checksum_of() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | awk '{print $1}'
	elif command -v shasum >/dev/null 2>&1; then
		shasum -a 256 "$1" | awk '{print $1}'
	else
		echo "sha256sum/shasum not available; cannot verify migration checksums." >&2
		exit 1
	fi
}

if [[ "$ACTION" == "--status" ]]; then
	# Read-only: never creates schema_migrations. A
	# connection/query failure is an error (shown, nonzero
	# exit); only an absent schema_migrations table means
	# "everything is pending".
	if ! table_exists="$("${PSQL[@]}" -X -At -v ON_ERROR_STOP=1 -c "
		SELECT to_regclass('public.schema_migrations')
			IS NOT NULL;" 2>&1)"; then
		echo "ERROR: could not query database for migration status:" >&2
		echo "$table_exists" >&2
		exit 1
	fi
	applied=""
	if [[ "$table_exists" == "f" ]]; then
		echo "Note: schema_migrations table does not exist yet; no migration has been applied."
	elif [[ "$table_exists" == "t" ]]; then
		# Older schema_migrations tables may lack the
		# checksum column (the runner adds it on apply);
		# report those rows as applied without checksum.
		if ! has_checksum="$("${PSQL[@]}" -X -At -v ON_ERROR_STOP=1 -c "
			SELECT EXISTS (
				SELECT 1 FROM information_schema.columns
				WHERE table_schema = 'public'
				  AND table_name = 'schema_migrations'
				  AND column_name = 'checksum'
			);" 2>&1)"; then
			echo "ERROR: could not query database for migration status:" >&2
			echo "$has_checksum" >&2
			exit 1
		fi
		if [[ "$has_checksum" == "t" ]]; then
			status_sql="SELECT version || ' ' || COALESCE(checksum, '') FROM schema_migrations ORDER BY version;"
		else
			status_sql="SELECT version || ' ' FROM schema_migrations ORDER BY version;"
		fi
		if ! applied="$("${PSQL[@]}" -X -At -v ON_ERROR_STOP=1 -c "$status_sql" 2>&1)"; then
			echo "ERROR: could not query database for migration status:" >&2
			echo "$applied" >&2
			exit 1
		fi
	else
		echo "ERROR: unexpected response checking schema_migrations: $table_exists" >&2
		exit 1
	fi
	for file in "${MIGRATION_FILES[@]}"; do
		version="$(basename "$file")"
		checksum="$(checksum_of "$file")"
		line="$(printf '%s\n' "$applied" | awk -v v="$version" '$1 == v {print; exit}')"
		if [[ -z "$line" ]]; then
			echo "PENDING  $version"
		elif [[ "$line" == "$version $checksum" || "$line" == "$version " ]]; then
			echo "APPLIED  $version"
		else
			echo "CHANGED  $version (file checksum differs from applied migration)"
		fi
	done
	exit 0
fi

echo "Starting database migrations (mode: $MODE, database: $DB_NAME)..."

{
	cat <<'SQL'
SET lock_timeout = '30s';
SET statement_timeout = '10min';
SELECT pg_advisory_lock(84621, 1);

CREATE TABLE IF NOT EXISTS schema_migrations (
	version VARCHAR(255) PRIMARY KEY,
	checksum VARCHAR(64),
	executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE schema_migrations
	ADD COLUMN IF NOT EXISTS checksum VARCHAR(64);
SQL

	for file in "${MIGRATION_FILES[@]}"; do
		version="$(basename "$file")"
		checksum="$(checksum_of "$file")"

		cat <<SQL

SELECT NOT EXISTS (
	SELECT 1 FROM schema_migrations WHERE version = '$version'
) AS should_run \\gset

SELECT EXISTS (
	SELECT 1 FROM schema_migrations
	WHERE version = '$version'
	  AND checksum IS NOT NULL
	  AND checksum <> '$checksum'
) AS checksum_changed \\gset

\\if :checksum_changed
	\\echo ERROR: migration $version was already applied with a different checksum; refusing to continue.
	SELECT 1 / 0;
\\endif

\\if :should_run
	\\echo Applying migration: $version
	BEGIN;
SQL

		cat "$file"

		cat <<SQL

	INSERT INTO schema_migrations (version, checksum)
	VALUES ('$version', '$checksum');

	COMMIT;
	\\echo Migration completed: $version
\\else
	\\echo Already applied: $version
\\endif
SQL
	done

	echo "SELECT pg_advisory_unlock(84621, 1);"

} | "${PSQL[@]}" -X -v ON_ERROR_STOP=1

echo "Database migrations completed successfully."
