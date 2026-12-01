# TPT Transport - common developer tasks.
# Requires Docker (for up/seed) and PHP 8.4+ with Composer (for test).

COMPOSE ?= docker compose
PHPUNIT := backend/vendor/bin/phpunit --configuration phpunit.xml

.PHONY: help install up down migrate seed test openapi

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
