#!/usr/bin/env bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MIGRATIONS_DIR="$ROOT_DIR/.conf/postgresql/migrations"

DB_USER="${DB_USER:-admin}"
DB_NAME="${DB_NAME:-stock_control_db}"

MODE="${1:-docker}"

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
            psql -h 127.0.0.1
            -w
            -U "$DB_USER"
            -d "$DB_NAME"
        )
        ;;
	*)
		echo "Invalid mode: $MODE" >&2
		exit 1
		;;
esac

if [[ ! -d "$MIGRATIONS_DIR" ]]; then
	echo "Migrations directory not found." >&2
	exit 1
fi

echo "Starting database migrations..."

{
	cat <<'SQL'
SELECT pg_advisory_lock(84621, 1);

CREATE TABLE IF NOT EXISTS schema_migrations (
	version VARCHAR(255) PRIMARY KEY,
	executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
SQL

	for file in "$MIGRATIONS_DIR"/*.sql; do
		[[ -f "$file" ]] || continue

		version="$(basename "$file")"

		if [[ ! "$version" =~ ^[0-9]+_[a-zA-Z0-9_]+\.sql$ ]]; then
			echo "Invalid migration filename: $version" >&2
			exit 1
		fi

		cat <<SQL

SELECT NOT EXISTS (
	SELECT 1
	FROM schema_migrations
	WHERE version = '$version'
) AS should_run \gset

\if :should_run
	\echo Applying migration: $version
	BEGIN;
SQL

		cat "$file"

		cat <<SQL

	INSERT INTO schema_migrations (version)
	VALUES ('$version');

	COMMIT;
	\echo Migration completed: $version
\else
	\echo Already applied: $version
\endif
SQL

	done

	echo "SELECT pg_advisory_unlock(84621, 1);"

} | "${PSQL[@]}" -X -v ON_ERROR_STOP=1

echo "Database migrations completed successfully."