.PHONY: start down migrate

start:
	docker compose up -d
	@echo "Waiting for postgres..."
	sleep 5
	$(MAKE) migrate
	@echo "Local IP Address: http://$$(ifconfig | grep -Eo 'inet (addr:)?([0-9]*\.){3}[0-9]*' | grep -Eo '([0-9]*\.){3}[0-9]*' | grep -v '127.0.0.1' | head -n 1):8889/"

down:
	docker compose down

migrate:
	@if [ "$$(docker compose exec -T postgres-db psql -U admin -d stock_control_db -At -v ON_ERROR_STOP=1 -c "SELECT to_regclass('public.users') IS NOT NULL;")" = "f" ]; then \
		echo "Initializing database schema..."; \
		docker compose exec -T postgres-db psql -U admin -d stock_control_db -v ON_ERROR_STOP=1 < .conf/postgresql/postgresql-dump.sql; \
	fi
	./bin/migrate-database.sh docker