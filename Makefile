MAKEFLAGS += --no-print-directory
.DEFAULT_GOAL := help
Makefile: ;
EDUFY_SECRETS_DIR ?= $(CURDIR)/.local/secrets
export EDUFY_SECRETS_DIR
export SERVICE MODULE SUITE FILTER

.PHONY: help workspace-init workspace-preflight workspace-check docs-install docs-dev docs-build docs-preview suite secrets-init secrets-check FORCE

help:
	@echo 'Workspace'
	@echo '  make workspace-init | workspace-preflight    Set up and check local tools'
	@echo '  make workspace-check                 Validate service boundaries and contracts'
	@echo '  make suite SERVICE=school MODULE=Journal SUITE=unit [FILTER=...]'
	@echo '  make docs-install | docs-dev | docs-build | docs-preview'
	@echo 'Production'
	@echo '  make secrets-init | secrets-check    Prepare or verify file-backed credentials'
	@echo '  make prod-config | prod-release-order | prod-deploy-code | prod-doctor'
	@echo '  See docs/operations/releases/deployment.md for release inputs.'
	@echo '  make legacy-help                     Show historical Docker targets'

workspace-init:
	@tools/bin/workspace-env init

workspace-preflight:
	@tools/bin/workspace-env check

workspace-check:
	@php tools/bin/workspace check
	@php tools/bin/contracts check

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
