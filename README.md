# Edufy

Edufy is a hybrid multi-service educational platform organized around independently built Laravel 13 / PHP 8.6 services, aligned with FlexCRM's architectural, governance, Clean Architecture, and Zero-Trust runtime standards (**S00–S21**).

## Architecture Overview

- **`apps/`** — 14 Laravel services: 12 schema-owning domain services (`ai`, `commerce`, `community`, `content`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `public`, `school`) and 2 schema-free BFFs (`admin`, `student`).
- **`modules/<service>/<Module>/`** — 21 domain modules structured into the 5 Clean Architecture layers (`Domain`, `Application`, `Infrastructure`, `Presentation`, `Contracts`), each declaring a zero-I/O `<Module>ModuleManifest.php`, `<Module>ServiceProvider.php`, `CONTEXT.md`, and `tests/owner-boundaries.json`.
- **`packages/`** — 6 product-neutral chassis packages: `kernel`, `sdk` (Ring-1 attributes & `ModuleManifest`), `wire` (HMAC-SHA256 signing, context header, nonce replay fence, deadlines), `outbox` (fault-isolated worker loop, quarantine, CAS intents), `runtime` (3-phase `OperationPipeline`, `ManifestCompiler`, RFC 9457 `ProblemProjector`, `OtelPiiRedactor`, `FpmChildHygieneGuard`), and `testing` (`TestRunJournal`, `ModuleComplianceSuite`, `LaravelDestructiveGuard`).
- **`contracts/`** — Wire, HTTP, event, and shared RFC 9457 / wire-envelope / outbox / MCP schemas.
- **`architecture/`** — 18 governance manifests with 1:1 JSON Schema coverage (`cells`, `advisory-lock-seeds`, `in-tx-allowlist`, `rls-exceptions`, `schedules`, `access-catalog`, `data-ownership`, `capabilities`, `modules`, etc.).
- **`docker/`** — Hardened PHP/Nginx/FPM qualification configs, PgBouncer 1.26.1, fail-closed `pg_hba.conf`, `artifacts.lock`, modular cell fragments (`docker/cells/<service>/compose.yaml`), and `compose.prod.zero-trust.yaml` (4-Net Zero-Trust).

## Quick Start & Quality Gates

Run `make help` for the full command list:

```sh
make check-php lint-php      # PHP 8.6 check and tracked syntax lint
make sync-cells naming-lint  # Single-source-of-truth cell & module layout lint
make manifest-compile        # Verify deterministic AOT module manifest digest
make phpstan-l9              # PHPStan Level 9 on SDK, chassis primitives, tools/src
make test-tools test-docker  # Tooling unit tests & 4-Net Zero-Trust compose test
make prod-check prod-doctor  # Compose drift, 29 hardening negatives, runtime doctor
make suite SERVICE=school MODULE=Journal SUITE=unit
```

See [AGENTS.md](AGENTS.md) for invariants **S00–S21**, [plan/EXECUTION.md](plan/EXECUTION.md) for execution discipline and resource cleanup, and [docker/README.md](docker/README.md) for local and Zero-Trust Docker workflows.

## Read the Documentation

Open `/documentation/` on your installation's HTTPS origin and sign in with an active platform administrator account. To edit documentation locally (Node.js 24+/26), run `make docs-install && make docs-dev`.

## Axioma Soft / Private Packages

Private package checkouts live under `.private/` (never committed or vendored). Pin updates and verification run through `tools/bin/fetch-private --check` and `tools/bin/workspace check`. Zero vendor migrations are loaded automatically (**S21**).
