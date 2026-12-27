# TPT Transport - common developer tasks.
# Requires Docker (for up/seed) and PHP 8.4+ with Composer (for test).

COMPOSE ?= docker compose
PHPUNIT := backend/vendor/bin/phpunit --configuration phpunit.xml

.PHONY: help install up down migrate seed test openapi doctor demo reset-ratelimits hooks

help: ## Show available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  %-10s %s\n", $$1, $$2}'

install: ## Install backend and frontend dependencies
	composer install --working-dir=backend
	cd frontend/passenger && npm ci

up: ## Start all services (builds images) and apply migrations
	$(COMPOSE) up -d --build
	$(MAKE) migrate

down: ## Stop all services
	$(COMPOSE) down

migrate: ## Apply pending database migrations to the running database
	$(COMPOSE) exec app php /var/www/database/migrate.php

seed: ## Load the demo seed data into the running database
	$(COMPOSE) exec app php /var/www/database/seed.php

test: ## Run the PHPUnit suites
	$(PHPUNIT)

openapi: ## Regenerate the OpenAPI spec (Swagger UI at /api-docs/) and the Postman collection
	php backend/scripts/generate-openapi.php
	php backend/scripts/generate-postman.php

doctor: ## Check Docker, ports, required env vars and pending migrations
	bash scripts/doctor.sh

demo: ## Start the stack, load demo data, then print URLs and seeded accounts
	$(MAKE) up
	$(MAKE) seed
	@echo ""
	@echo "TPT Transport is running."
	@echo "  Passenger app:  http://localhost:8000/passenger/"
	@echo "  API:            http://localhost:8000/api/"
	@echo "  API docs:       http://localhost:8000/api-docs/"
	@echo ""
	@echo "Seeded accounts (password in brackets):"
	@echo "  admin@tpt.com      [admin123]"
	@echo "  operator@tpt.com   [operator123]"
	@echo "  driver@tpt.com     [driver123]"
	@echo "  passenger@tpt.com  [passenger123]"
	@echo ""
	@echo "WARNING: these passwords are public. Change them before exposing this stack, and never use them in shared or staging environments."

reset-ratelimits: ## Clear rate-limit counters and blocks on the dev database (login lockouts)
	$(COMPOSE) exec -T db psql -U postgres -d tpt_transport -c "TRUNCATE rate_limits;"

hooks: ## Enable the repo's git hooks (pre-commit runs PHPCS on staged PHP files)
	chmod +x .githooks/pre-commit
	git config core.hooksPath .githooks
	@echo "Git hooks enabled from .githooks/. Skip once with SKIP_PHPCS=1 git commit ..."
