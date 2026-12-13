# eTaxMap / LUMIS — developer shortcuts. Everything runs in Docker.
# Windows without make: run the docker compose commands shown on each line.

DC = docker compose
APP = $(DC) exec app

.PHONY: setup up down logs migrate seed fresh test test-backend test-frontend lint shell psql

setup:            ## First run: env file, images, dependencies, database
	@test -f backend/.env || cp backend/.env.example backend/.env
	$(DC) build
	$(DC) up -d
	$(APP) composer install --no-interaction
	$(APP) php artisan key:generate
	$(APP) php artisan migrate --force

up:               ## Start the whole stack
	$(DC) up -d

down:             ## Stop the stack (data volumes are kept)
	$(DC) down

logs:
	$(DC) logs -f --tail=100

migrate:
	$(APP) php artisan migrate

seed:
	$(APP) php artisan db:seed

fresh:            ## Drop and rebuild the dev database
	$(APP) php artisan migrate:fresh --seed

test: test-backend test-frontend

test-backend:
	$(APP) ./vendor/bin/pest

test-frontend:
	$(DC) exec vite npx vitest run

lint:
	$(APP) ./vendor/bin/pint --test
	$(APP) ./vendor/bin/phpstan analyse --memory-limit=1G
	$(DC) exec vite npm run lint:check
	$(DC) exec vite npm run type-check

shell:
	$(APP) bash

psql:
	$(DC) exec db psql -U etaxmap etaxmap
