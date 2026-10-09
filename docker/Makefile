export TEST_RUN_ID
export TEST_QUEUE_MODE
export TEST_CACHE_MODE
export EDUFY_IMAGE
export EDUFY_SERVICE
export APP_REVISION
export MODULE
export INCLUDE_CONSUMERS

.PHONY: help up down build restart ps logs logs-core shell artisan composer npm perms \
        workers-up workers-down \
        db-migrate db-fresh db-seed db-create-test test-env-create test-env-destroy test test-module test-preflight test-artisan clear-cache \
        queue-restart scheduler-restart image \
        prod-up prod-down prod-restart prod-artisan prod-db-migrate prod-deploy-code prod-doctor

# Dev compose читает .env (приложение) и .env.docker (порты/uid/gid).
# При --env-file docker compose перестаёт авто-читать .env, поэтому передаём оба явно.
DOCKER_COMPOSE_DEV := docker compose
ifeq ($(wildcard .env.docker),.env.docker)
DOCKER_COMPOSE_DEV := docker compose --env-file .env --env-file .env.docker
endif

COMPOSE_PROD := docker compose -f compose.prod.yaml --env-file .env --env-file .env.docker

help:
	@echo "DEV:"
	@echo "  make up | down | build | restart | ps        — управление стеком"
	@echo "  make logs | logs-core                         — логи app / app+queue+scheduler"
	@echo "  make shell                                    — bash в контейнере app"
	@echo "  make artisan ARGS=\"migrate\"                   — artisan в app"
	@echo "  make composer ARGS=\"install\" | npm ARGS=\"i\"   — composer / npm"
	@echo "  make db-migrate | db-fresh | db-seed          — миграции / сиды"
	@echo "  make db-create-test                           — создать edufy_test + pgvector"
	@echo "  make test-env-create TEST_RUN_ID=<id>         — выделить test DB и storage"
	@echo "  TEST_RUN_ID=<id> make test | test-preflight   — PHP-тесты / preflight"
	@echo "  TEST_RUN_ID=<id> make test-module MODULE=<name> [SUITE=application]  — tools/bin/test (A4.1)"
	@echo "  make test-env-destroy TEST_RUN_ID=<id>        — удалить только ресурсы запуска"
	@echo "  make clear-cache                              — artisan optimize:clear"
	@echo "  make perms                                    — ACL на storage/ и bootstrap/cache/ для uid 33"
	@echo "  make workers-up | workers-down                — queue+scheduler (профиль workers, после миграций)"
	@echo "  make image EDUFY_SERVICE=<service>              — образ сервиса (tools/bin/image, A2.5)"
	@echo "PROD (compose.prod.yaml):"
	@echo "  make prod-up | prod-down | prod-restart"
	@echo "  make prod-artisan ARGS=\"...\" | prod-db-migrate | prod-deploy-code | prod-doctor"

# Права на bind-mount для контейнера. Образ serversideup запускается РУТЛЕСС от
# www-data (uid 33), а storage/ и bootstrap/cache/ на хосте принадлежат uid
# разработчика с правами 775 — uid 33 не попадает ни в owner, ни в group и не может
# писать. Симптом: `/up` отдаёт 500 («tempnam(): file created in the system's
# temporary directory» → Blade не может скомпилировать вьюху), контейнер уходит в
# `unhealthy`. PUID/PGID из compose это НЕ чинят: в базовом образе нет ремапа
# (в entrypoint.d есть 5-fpm-pool-user.sh и 20-init-storage-permissions.sh, но
# обработчика PUID нет), и оба скрипта требуют root, которого рутлесс-контейнер не имеет.
# Лечим ACL'ом на хосте: uid 33 получает rwX точечно, ownership и права остальных
# не меняются (chown сломал бы host-side composer/npm, chmod 777 — небезопасен).
# ACL ставится ТОЛЬКО на каталоги и ТОЛЬКО на те, которыми владеет текущий
# пользователь: файлы и подкаталоги, созданные контейнером, уже принадлежат uid 33
# (писать в них он может), а `setfacl` на чужой inode возвращает
# `Operation not permitted` — рекурсия по всему дереву падала бы после первого
# прогона. `default:`-запись на каталоге покрывает всё, что появится в нём дальше.
perms:
	@if ! command -v setfacl >/dev/null 2>&1; then \
		echo "perms: setfacl не найден — установите пакет acl либо выдайте uid 33 право записи вручную"; \
		exit 0; \
	fi; \
	find storage bootstrap/cache -type d -user "$$(id -u)" -print0 \
		| xargs -0 --no-run-if-empty setfacl -m u:33:rwX -m d:u:33:rwX; \
	echo "perms: uid 33 (www-data) получил rwX на каталоги storage/ и bootstrap/cache/"

up:
	@$(MAKE) perms
	$(DOCKER_COMPOSE_DEV) up -d

down:
	$(DOCKER_COMPOSE_DEV) down

build:
	@$(MAKE) perms
	$(DOCKER_COMPOSE_DEV) up -d --build

restart:
	$(DOCKER_COMPOSE_DEV) restart

ps:
	$(DOCKER_COMPOSE_DEV) ps

logs:
	$(DOCKER_COMPOSE_DEV) logs -f app

logs-core:
	$(DOCKER_COMPOSE_DEV) logs -f app queue scheduler

shell:
	$(DOCKER_COMPOSE_DEV) exec app bash

artisan:
	$(DOCKER_COMPOSE_DEV) exec app php artisan $(ARGS)

composer:
	$(DOCKER_COMPOSE_DEV) exec app composer $(ARGS)

npm:
	$(DOCKER_COMPOSE_DEV) exec vite npm $(ARGS)

db-migrate:
	$(DOCKER_COMPOSE_DEV) exec app php artisan migrate

db-fresh:
	$(DOCKER_COMPOSE_DEV) exec app php artisan migrate:fresh

db-seed:
	$(DOCKER_COMPOSE_DEV) exec app php artisan db:seed

db-create-test:
	bash docker/postgres/create-test-db.sh dev

test-env-create:
	@bash scripts/test-resource-run.sh create

test-env-destroy:
	@bash scripts/test-resource-run.sh destroy

# Все тестовые входы используют один run-scoped guard и фактическое подключение.
test-preflight:
	@bash scripts/test-resource-run.sh preflight

test:
	@bash scripts/test-resource-run.sh test $(ARGS)

# A4.1: scripts/test-module.php is replaced by tools/bin/test (apps/<service> vendor, disposable PostgreSQL, guarded run).
test-module:
	@TEST_RUN_ID=$(TEST_RUN_ID) docker compose -f docker/compose.tools.yaml -p edufy-test-$(TEST_RUN_ID) --profile db run --rm test module $(MODULE) --suite $(or $(SUITE),application) $(ARGS)

test-artisan:
	@bash scripts/test-resource-run.sh artisan $(ARGS)

clear-cache:
	$(DOCKER_COMPOSE_DEV) exec app php artisan optimize:clear

# Воркеры живут в профиле `workers` (см. compose.yaml): до первых миграций
# database-драйверы очереди и кэша не имеют таблиц, и воркер уходит в restart-loop.
workers-up:
	$(DOCKER_COMPOSE_DEV) --profile workers up -d queue scheduler

workers-down:
	$(DOCKER_COMPOSE_DEV) --profile workers stop queue scheduler

queue-restart:
	$(DOCKER_COMPOSE_DEV) --profile workers restart queue

scheduler-restart:
	$(DOCKER_COMPOSE_DEV) --profile workers restart scheduler

# A2.5: per-service images are built by tools/bin/image (docker/app.Dockerfile); the legacy artifact builder was removed.
image:
	php tools/bin/image build $(EDUFY_SERVICE)

# --- PROD (compose.prod.yaml) ---
prod-up:
	$(COMPOSE_PROD) up -d

prod-down:
	$(COMPOSE_PROD) down

prod-restart:
	$(COMPOSE_PROD) restart app queue scheduler

prod-artisan:
	$(COMPOSE_PROD) exec -T app php artisan $(ARGS)

prod-db-migrate:
	@$(MAKE) prod-artisan ARGS="migrate --force"

prod-deploy-code:
	@echo "Select a verified EDUFY_IMAGE and use prod-up to recreate containers; migrations/rollout policy: P7."
	@exit 1

prod-doctor:
	@echo "== prod compose ps =="
	@$(COMPOSE_PROD) ps
	@echo ""
	@echo "== app health (/up) =="
	@$(COMPOSE_PROD) exec -T app sh -lc 'curl -fsS http://127.0.0.1:8080/up >/dev/null && echo "OK: /up" || echo "FAIL: /up"'
