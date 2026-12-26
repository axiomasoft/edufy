export TEST_RUN_ID
export TEST_QUEUE_MODE
export TEST_CACHE_MODE
export EDUFY_SERVICE
export APP_REVISION
export MODULE
export INCLUDE_CONSUMERS

.PHONY: help up down restart ps logs contour-list contour-up contour-verify contour-down \
        db-create-test test-env-create test-env-destroy test test-module test-preflight test-artisan image \
        prod-config prod-up prod-down prod-ps prod-logs prod-restart prod-artisan \
        prod-infra prod-release-order prod-db-migrate prod-deploy-code prod-doctor

DOCKER_COMPOSE_DEV := tools/bin/workspace-env run docker compose -f compose.yaml
ifeq ($(wildcard .env),.env)
DOCKER_COMPOSE_DEV += --env-file .env
endif
ifeq ($(wildcard .env.docker),.env.docker)
DOCKER_COMPOSE_DEV += --env-file .env.docker
endif

CONTOUR ?= enrollment

RELEASE_BUNDLE ?= storage/hybrid/release
PROD_PHP ?= $(or $(EDUFY_PHP_BINARY),php8.6)
PROD_DOCKER ?= $(or $(EDUFY_DOCKER_BIN),docker)
PROD_ENV = $(or $(ADMITTED_ENV),$(RELEASE_BUNDLE)/admitted.env)
PROD_ADMISSION = $(if $(or $(ADMITTED_ENV),$(ADMITTED_RECEIPT)),\
	--env-file="$(PROD_ENV)" $(if $(ADMITTED_RECEIPT),--receipt="$(ADMITTED_RECEIPT)"),\
	--bundle="$(RELEASE_BUNDLE)")
EDUFY_SECRET_MODE ?= env
export EDUFY_SECRET_MODE EDUFY_SECRETS_DIR
ifeq ($(EDUFY_SECRET_MODE),files)
PROD_COMPOSE_FILE := compose.prod.files.yaml
PROD_CHECK_MODE := --files
PROD_CHECK_SECRETS = $(PROD_PHP) tools/bin/secrets check;
else ifeq ($(EDUFY_SECRET_MODE),env)
PROD_COMPOSE_FILE := compose.prod.yaml
else
$(error EDUFY_SECRET_MODE must be env or files)
endif
COMPOSE_PROD = "$(PROD_DOCKER)" compose --env-file "$(PROD_ENV)" -f $(PROD_COMPOSE_FILE)

help:
	@echo "DEV:"
	@echo "  make up | down | restart | ps | logs          — PostgreSQL and Redis"
	@echo "  make contour-list | contour-up | contour-verify | contour-down [ARGS=...]"
	@echo "  make db-create-test                            — create edufy_test + pgvector"
	@echo "  TEST_RUN_ID=<id> make test | test-preflight"
	@echo "  TEST_RUN_ID=<id> make test-module MODULE=<name> [SUITE=application]"
	@echo "  make image EDUFY_SERVICE=<service>"
	@echo "PROD (compose.prod.yaml):"
	@echo "  make prod-config                              — проверить Compose и admission receipt"
	@echo "  make prod-up [SERVICE=<role>] [FORCE_RECREATE=1]"
	@echo "  make prod-down | prod-ps | prod-logs | prod-restart [SERVICE=<role>]"
	@echo "  make prod-artisan SERVICE=<id> ARGS=\"...\""
	@echo "  make prod-release-order | prod-infra | prod-db-migrate | prod-deploy-code [RELEASE_BUNDLE=<dir>]"
	@echo "  make prod-doctor [SERVICE=<role>]"

up:
	$(DOCKER_COMPOSE_DEV) up -d

down:
	$(DOCKER_COMPOSE_DEV) down

restart:
	$(DOCKER_COMPOSE_DEV) restart

ps:
	$(DOCKER_COMPOSE_DEV) ps

logs:
	$(DOCKER_COMPOSE_DEV) logs -f

contour-list:
	tools/bin/dev-contour list

contour-up contour-verify contour-down:
	tools/bin/dev-contour $(@:contour-%=%) "$(CONTOUR)" $(ARGS)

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

# Owner runner: scripts/test-module.php is replaced by tools/bin/test (apps/<service> vendor, disposable PostgreSQL, guarded run).
test-module:
	@TEST_RUN_ID=$(TEST_RUN_ID) docker compose -f docker/compose.tools.yaml -p edufy-test-$(TEST_RUN_ID) --profile db run --rm test module $(MODULE) --suite $(or $(SUITE),application) $(ARGS)

test-artisan:
	@bash scripts/test-resource-run.sh artisan $(ARGS)

# Per-service images are built by tools/bin/image (docker/app.Dockerfile); the legacy artifact builder was removed.
image:
	php tools/bin/image build $(EDUFY_SERVICE)

# --- PROD (compose.prod.yaml) ---
# Keep verification and every Compose operation in this recipe on the same private copy.
define verified_production
	set -eu; \
	snapshot="$$(mktemp -d)"; \
	trap 'rm -rf -- "$$snapshot"' EXIT; \
	trap 'exit 1' HUP INT TERM; \
	$(PROD_CHECK_SECRETS) cp "$(PROD_COMPOSE_FILE)" "$$snapshot/compose.prod.yaml"; \
	$(PROD_PHP) tools/bin/compose-prod --check "$$snapshot/compose.prod.yaml" $(PROD_CHECK_MODE); \
	$(PROD_PHP) tools/bin/release-admit $(PROD_ADMISSION) --snapshot-bundle="$$snapshot/bundle"; \
	EDUFY_DOCKER_BIN="$(PROD_DOCKER)" $(PROD_PHP) tools/bin/release-admit --verify-compose --compose-file="$$snapshot/compose.prod.yaml" --bundle="$$snapshot/bundle"; \
	compose() { "$(PROD_DOCKER)" compose --env-file "$$snapshot/bundle/admitted.env" -f "$$snapshot/compose.prod.yaml" "$$@"; };
endef

prod-config:
	@$(verified_production) true

COMPOSE_PARALLEL_LIMIT ?= 4
production_up = COMPOSE_PARALLEL_LIMIT=$(COMPOSE_PARALLEL_LIMIT) compose up -d --wait

PROD_STORAGE_SCRIPT = \
	$$config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR); \
	$$roles = $$argv[1] === "" ? $$config["services"] : [$$config["services"][$$argv[1]]]; \
	$$storage = []; \
	foreach ($$roles as $$role) { \
		foreach ($$role["volumes"] ?? [] as $$mount) { \
			if ($$mount["type"] === "volume" && $$mount["target"] === "/var/www/html/storage") { \
				$$storage[$$mount["source"]] ??= $$role["image"]; \
			} \
		} \
	} \
	foreach ($$storage as $$source => $$image) { \
		echo $$config["name"], " ", $$source, " ", $$config["volumes"][$$source]["name"], " ", $$image, PHP_EOL; \
	}

# Resolve each shared mount once from the same verified Compose snapshot used for rollout.
define init_production_storage
	storage_config="$$(compose config --format json)"; \
	storage_volumes="$$(printf '%s\n' "$$storage_config" | $(PROD_PHP) -r '$(PROD_STORAGE_SCRIPT)' -- "$(1)")"; \
	if [ -n "$$storage_volumes" ]; then \
		printf '%s\n' "$$storage_volumes" | while read -r project source volume image; do \
			"$(PROD_DOCKER)" volume create --label "com.docker.compose.project=$$project" \
				--label "com.docker.compose.volume=$$source" "$$volume" >/dev/null; \
			"$(PROD_DOCKER)" run --rm --pull=never --network=none --user 0:0 --entrypoint php \
				--mount "type=volume,source=$$volume,target=/var/www/html/storage,volume-nocopy" \
				"$$image" /usr/local/lib/edufy/init-storage.php; \
		done; \
	fi
endef

prod-up:
	@$(verified_production) \
	if [ -n "$(SERVICE)" ]; then \
		services="$$(compose config --services)"; \
		if ! printf '%s\n' "$$services" | grep -Fxq -- "$(SERVICE)"; then \
			echo "Service is outside the default production rollout: $(SERVICE)" >&2; exit 1; \
		fi; \
		set -- "$(SERVICE)"; \
	fi; \
	$(call init_production_storage,$${1:-}); \
	$(production_up) $(if $(filter 1,$(FORCE_RECREATE)),--force-recreate) "$$@"

prod-down:
	$(COMPOSE_PROD) down $(SERVICE)

prod-ps:
	$(COMPOSE_PROD) ps $(SERVICE)

prod-logs:
	$(COMPOSE_PROD) logs -f $(SERVICE)

prod-restart:
	@$(verified_production) \
	compose restart $(SERVICE)

prod-artisan:
	@test -n "$(SERVICE)" && test -f "apps/$(SERVICE)/service.json" || { echo 'Usage: make prod-artisan SERVICE=<id> ARGS="..."' >&2; exit 1; }
	@$(verified_production) \
	$(call init_production_storage,$(SERVICE)-http); \
	compose run --rm -T "$(SERVICE)-http" php artisan $(ARGS)

prod-release-order:
	@echo '1. Start healthy pgsql and redis (make prod-infra). Provision the owner roles and schemas during initial setup.'
	@echo '2. Migrate each owner with its migrator and grant runtime privileges (tools/bin/db migrate all).'
	@echo '3. Seed the Platform scope levels, then sync both catalogs from their admitted images (tools/bin/release-catalogs).'
	@echo '4. Prepare AI partitions (php tools/bin/db maintenance ai ai:ensure-partitions as ai_maintenance).'
	@echo '5. Start or switch the admitted application roles (make prod-up).'
	@echo 'make prod-db-migrate runs steps 1–4 against a provisioned database. make prod-deploy-code also runs step 5.'

prod-infra:
	@$(verified_production) \
	compose up -d --wait pgsql redis

# db runs from the release checkout with separate migrator and maintenance credentials.
# Catalog sync gets only its target's runtime environment and image from Compose.
PROD_CATALOG_SCRIPT = \
	$$config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR); \
	foreach (["platform", "notifications"] as $$owner) { \
		$$app = $$config["services"][$$owner."-http"]; \
		$$env = array_intersect_key(getenv(), array_flip(["PATH", "HOME", "DOCKER_CONFIG", "DOCKER_HOST", "DOCKER_CONTEXT", \
			"DOCKER_CERT_PATH", "DOCKER_TLS_VERIFY", "EDUFY_HEAVY_LOCK", "EDUFY_HEAVY_LOCK_TIMEOUT", "EDUFY_SECRETS_DIR"])); \
		$$env += ["EDUFY_RELEASE_NETWORK" => $$config["networks"]["edufy_network"]["name"]] + $$app["environment"]; \
		$$job = proc_open(["tools/bin/release-catalogs", $$owner, $$app["image"]], [STDIN, STDOUT, STDERR], $$pipes, null, $$env); \
		$$status = is_resource($$job) ? proc_close($$job) : 1; \
		if ($$status !== 0) { exit($$status); } \
	}
define migrate_production
	compose up -d --wait pgsql redis; \
	APP_ENV=production APP_DEBUG=false $(PROD_PHP) tools/bin/db migrate all; \
	compose run --rm -T --no-deps platform-http php artisan db:seed --class='Platform\Database\Seeders\SetScopeLevelsSeeder' --force --no-interaction; \
	config="$$(compose config --format json)"; \
	printf '%s\n' "$$config" | $(PROD_PHP) -r '$(PROD_CATALOG_SCRIPT)'; \
	APP_ENV=production APP_DEBUG=false $(PROD_PHP) tools/bin/db maintenance ai ai:ensure-partitions
endef

prod-db-migrate:
	@$(verified_production) \
	$(call init_production_storage,platform-http); \
	$(migrate_production)

prod-deploy-code:
	@$(verified_production) \
	$(call init_production_storage); \
	$(migrate_production); \
	$(production_up)

# An exited one-off command must not count as a service container.
PROD_CONTAINER_STATE = \
	{{- if eq (index .Config.Labels "com.docker.compose.oneoff") "True" -}} one-off \
	{{- else -}} {{.State.Status}} \
	{{- if .State.Health}} {{.State.Health.Status}} \
	{{- else}} \
	{{- with .Config.Healthcheck}} \
	{{- if and .Test (ne (index .Test 0) "NONE")}} missing-health{{end}} \
	{{- end}}{{end}}{{end -}}

PROD_HEALTH_SCRIPT = \
	$$config = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR); \
	foreach ($$config["services"] as $$service => $$app) { \
		$$check = $$app["healthcheck"] ?? null; \
		$$required = $$check !== null && ! ($$check["disable"] ?? false) && ($$check["test"][0] ?? null) !== "NONE"; \
		echo $$service, "=", $$required ? "required" : "optional", PHP_EOL; \
	}

prod-doctor:
	@set -eu; \
	config="$$( $(COMPOSE_PROD) config --format json )"; \
	if [ "$$EDUFY_SECRET_MODE" = files ]; then \
		printf '%s\n' "$$config" | $(PROD_PHP) tools/bin/lib/secret-mount-check.php --compose-json=-; \
	fi; \
	roles="$$(printf '%s\n' "$$config" | $(PROD_PHP) -r '$(PROD_HEALTH_SCRIPT)')"; \
	if [ -n "$(SERVICE)" ]; then \
		if ! roles="$$(printf '%s\n' "$$roles" | grep -Fx -e "$(SERVICE)=required" -e "$(SERVICE)=optional")"; then \
			echo "FAIL: $(SERVICE) is missing from Compose" >&2; exit 1; \
		fi; \
	fi; \
	test -n "$$roles"; \
	status=0; \
	for role in $$roles; do \
		service="$${role%=*}"; health="$${role#*=}"; \
		if ! containers="$$( $(COMPOSE_PROD) ps --all --quiet "$$service" )" || [ -z "$$containers" ]; then \
			echo "FAIL: $$service has no container"; status=1; continue; \
		fi; \
		found=0; \
		for container in $$containers; do \
			if ! state="$$( "$(PROD_DOCKER)" inspect --format '$(PROD_CONTAINER_STATE)' "$$container" )"; then \
				echo "FAIL: $$service ($$container) inspect failed"; found=1; status=1; continue; \
			fi; \
			if [ "$$state" = one-off ]; then continue; fi; \
			found=1; \
			case "$$state:$$health" in \
				"running healthy:"*|running:optional) ;; \
				running:required) echo "FAIL: $$service ($$container) missing health status"; status=1; continue ;; \
				*) echo "FAIL: $$service ($$container) $$state"; status=1; continue ;; \
			esac; \
			if [ "$$EDUFY_SECRET_MODE" = files ] && [ "$$service" != redis ]; then \
				if ! EDUFY_DOCKER_BIN="$(PROD_DOCKER)" $(PROD_PHP) tools/bin/lib/secret-mount-check.php \
					--container="$$container" --service="$${service%%-*}" --secrets-dir="$$EDUFY_SECRETS_DIR"; then \
					status=1; continue; \
				fi; \
			fi; \
			case "$$service" in \
				*-http) if ! "$(PROD_DOCKER)" exec "$$container" curl -fsS http://127.0.0.1:8080/up >/dev/null; then \
					echo "FAIL: $$service ($$container) /up"; status=1; continue; \
				fi ;; \
			esac; \
			echo "OK: $$service ($$container) $$state"; \
		done; \
		if [ "$$found" -eq 0 ]; then echo "FAIL: $$service has no container"; status=1; fi; \
	done; \
	exit $$status
