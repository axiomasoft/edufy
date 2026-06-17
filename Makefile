MAKEFLAGS += --no-print-directory

.PHONY: help
help:
	@echo "Docker: цели из docker/Makefile (make up, make db-migrate, …)."
	@$(MAKE) -f docker/Makefile help

%:
	@$(MAKE) -f docker/Makefile $@
