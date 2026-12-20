.PHONY: start down migrate migrate-status

# Local docker compose database identity. Override when the
# compose .env uses different DB_USER_LOCAL / DB_NAME_LOCAL:
#   make migrate DB_USER=... DB_NAME=...
DB_USER ?= admin
DB_NAME ?= stock_control_db

start:
	docker compose up -d
	@echo "Waiting for postgres..."
	sleep 5
	$(MAKE) migrate
	@echo "Local IP Address: http://$$(ifconfig | grep -Eo 'inet (addr:)?([0-9]*\.){3}[0-9]*' | grep -Eo '([0-9]*\.){3}[0-9]*' | grep -v '127.0.0.1' | head -n 1):8889/"

down:
	docker compose down

# Fresh databases are initialized once from the dump; existing
# databases are only upgraded through versioned migrations.
# Never re-apply the dump over an existing production database.
migrate:
	@if [ "$$(docker compose exec -T postgres-db psql -U $(DB_USER) -d $(DB_NAME) -At -v ON_ERROR_STOP=1 -c "SELECT to_regclass('public.users') IS NOT NULL;")" = "f" ]; then \
		echo "Initializing database schema from postgresql-dump.sql..."; \
		docker compose exec -T postgres-db psql -U $(DB_USER) -d $(DB_NAME) -v ON_ERROR_STOP=1 < .conf/postgresql/postgresql-dump.sql; \
	fi
	DB_USER=$(DB_USER) DB_NAME=$(DB_NAME) bash ./bin/migrate-database.sh docker

migrate-status:
	DB_USER=$(DB_USER) DB_NAME=$(DB_NAME) bash ./bin/migrate-database.sh docker --status
