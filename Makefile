# LEGACY: root app removed in A2.5, see tools/bin/* (this file describes the removed root app; workspace tooling lives in tools/ and docker/compose.tools.yaml).
MAKEFLAGS += --no-print-directory
.DEFAULT_GOAL := legacy

.PHONY: legacy
legacy:
	@echo "LEGACY: root app removed in A2.5, see tools/bin/*. The targets below are the old root-app Docker helpers."
	@$(MAKE) help

.PHONY: help
help:
	@echo "Docker: цели из docker/Makefile (make up, make db-migrate, …)."
	@$(MAKE) -f docker/Makefile help

%:
	@$(MAKE) -f docker/Makefile $@
