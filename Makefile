MAKEFLAGS += --no-print-directory
.DEFAULT_GOAL := help
Makefile: ;
EDUFY_SECRETS_DIR ?= $(CURDIR)/.local/secrets
export EDUFY_SECRETS_DIR
export SERVICE MODULE SUITE FILTER
PHP_BIN ?= php8.6

.PHONY: help check-php lint-php workspace-init workspace-preflight workspace-check sync-cells naming-lint providers-check manifest-compile deptrac phpstan-l9 arch-check test-tools test-docker docs-install docs-dev docs-build docs-preview suite secrets-init secrets-check prod-check prod-doctor verify-oci FORCE

help:
	@echo 'Workspace'
	@echo '  make check-php | lint-php            Verify PHP 8.6 and syntax-check tracked PHP'
	@echo '  make workspace-init | workspace-preflight    Set up and check local tools'
	@echo '  make workspace-check                 Validate cells, manifests, contracts, naming, plans'
	@echo '  make deptrac | phpstan-l9 | arch-check       Run architecture and static analysis checks'
	@echo '  make test-tools | test-docker        Run tooling unit tests and 4-Net compose tests'
	@echo '  make suite SERVICE=school MODULE=Journal SUITE=unit [FILTER=...]'
	@echo '  make docs-install | docs-dev | docs-build | docs-preview'
	@echo 'Production'
	@echo '  make secrets-init | secrets-check    Prepare or verify file-backed credentials'
	@echo '  make prod-check | prod-doctor        Validate production compose and hardening posture'
	@echo '  make prod-config | prod-release-order | prod-deploy-code'
	@echo '  make verify-oci DIR=<oci-layout>     Verify OCI attestation manifest layout'
	@echo '  See docs/operations/releases/deployment.md for release inputs.'
	@echo '  make legacy-help                     Show historical Docker targets'

check-php:
	@$(PHP_BIN) -r 'if (PHP_VERSION_ID < 80600) { fwrite(STDERR, "PHP >= 8.6 required, found ".PHP_VERSION."\n"); exit(1); }'
	@echo "PHP OK: $$($(PHP_BIN) -r 'echo PHP_VERSION;')"

lint-php: check-php
	@git ls-files '*.php' 'apps/*/artisan' 'tools/bin/*' ':!tools/bin/lib/*.sh' ':!tools/bin/lib/*.py' ':!tools/bin/*.sh' ':!tools/bin/workspace-env' | \
		while IFS= read -r f; do \
			test -f "$$f" || continue; \
			head -n 1 "$$f" | grep -qE '^<\?php|^#!/usr/bin/env php' || continue; \
			$(PHP_BIN) -n -l "$$f" >/dev/null || { $(PHP_BIN) -n -l "$$f"; exit 1; }; \
		done
	@echo "lint-php: OK"

workspace-init:
	@tools/bin/workspace-env init

workspace-preflight:
	@tools/bin/workspace-env check

sync-cells:
	@$(PHP_BIN) tools/bin/sync-cells --check

naming-lint:
	@$(PHP_BIN) tools/bin/naming-lint --strict

providers-check:
	@$(PHP_BIN) tools/bin/workspace providers-check

manifest-compile:
	@$(PHP_BIN) tools/bin/manifest-compile --check

workspace-check: sync-cells naming-lint manifest-compile
	@$(PHP_BIN) tools/bin/plan-check
	@$(PHP_BIN) tools/bin/workspace check
	@$(PHP_BIN) tools/bin/contracts check

deptrac:
	@tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml --no-cache

phpstan-l9:
	@tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan-l9.neon --memory-limit=1G --no-progress

arch-check:
	@$(PHP_BIN) tools/tests/static-arch/run.php --self-audit
	@$(PHP_BIN) tools/tests/target-architecture.php

test-tools:
	@$(PHP_BIN) -r 'require "tools/vendor/autoload.php"; exit((new PHPUnit\TextUI\Application())->run(["phpunit", "--no-configuration", "--fail-on-skipped", "--fail-on-warning", "--fail-on-risky", "tools/tests/Unit/ToolingAlignmentTest.php"]));'

test-docker:
	@$(PHP_BIN) -r 'require "tools/vendor/autoload.php"; exit((new PHPUnit\TextUI\Application())->run(["phpunit", "--no-configuration", "--fail-on-skipped", "--fail-on-warning", "--fail-on-risky", "tools/tests/Docker/ComposeModuleCompositionTest.php"]));'

prod-check:
	@$(PHP_BIN) tools/bin/compose-prod --check
	@$(PHP_BIN) tools/bin/compose-prod --check --files
	@bash tools/tests/compose-prod-hardening.sh

prod-doctor:
	@$(PHP_BIN) tools/bin/prod-doctor --strict-compose

verify-oci:
	@test -n "$(DIR)" || { echo 'Set DIR=<oci-layout-dir>.' >&2; exit 2; }
	@bash tools/bin/verify-oci-attestations.sh "$(DIR)"

suite:
	@test -n "$$SERVICE" && test -n "$$MODULE" && test -n "$$SUITE" || { echo 'Set SERVICE, MODULE and SUITE.' >&2; exit 2; }
	@tools/bin/workspace-env run tools/bin/suite "$$SERVICE" "$$MODULE" "$$SUITE" $${FILTER:+"--filter=$$FILTER"}

docs-install:
	@npm --prefix docs ci

docs-dev:
	@npm --prefix docs run dev

docs-build:
	@npm --prefix docs run build

docs-preview:
	@npm --prefix docs run preview

secrets-init:
	@php tools/bin/secrets init

secrets-check:
	@php tools/bin/secrets check

.PHONY: legacy legacy-help
legacy legacy-help:
	@$(MAKE) -f docker/Makefile help

%: FORCE
	@$(MAKE) -f docker/Makefile $@

FORCE:
