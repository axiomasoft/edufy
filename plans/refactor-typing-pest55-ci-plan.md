# Edufy Refactoring Plan: Cleanup, Agelto-Style Agent Docs, PHP 8.6 / Latest Packages, Enum & DTO Typing, Pest 5.5 Test Speedup & Fast CI

- **Status**: `completed`
- **Owner**: Edufy Engineering
- **Repo**: `/home/vostrikov/projects/edufy`
- **Created**: `2026-12-26`

## Goal

Refactor Edufy end-to-end while keeping invariants S00–S21 intact:
1. Clean project noise (`.claude`, `CLAUDE.md`, `.artifacts`, `audits/packs-int`, legacy root configs, untracked caches) and rewrite `AGENTS.md` + `.ai/guidelines/guidelines.md` in the concise `agelto` style.
2. Update all PHP packages across `apps/*`, `packages/*`, `modules/*/*`, and `tools/` to PHP `^8.6` / latest releases including Pest `5.5`.
3. Strengthen domain and chassis typing with `declare(strict_types=1)`, `final readonly class` DTOs, string-backed Enums, typed constants, `#[\NoDiscard]`, Eloquent Enum casts, and expanded PHPStan L9/L8 coverage.
4. Port `TestDatabaseBaseline` / `TokenDatabase` / `RefreshTestDatabase` (schema-aware for PG19), eliminate duplicate `application` vs `integration` runs for single-module services, enable parallel Pest 5.5 execution, and refactor tests to idiomatic Pest 5.5.
5. Redesign `.github/workflows/tests.yml` (plus composite actions, `tools/ci/*`, `deep-checks.yml`, `.squawk.toml`, `.github/zizmor.yml`, `tools/tests/ci-contract.py`, `docs/development/ci.md`) inspired by `agelto` for fast, parallel host-PHP 8.6 CI.
6. Verify locally, clean up temporary resources, commit locally (without pushing), and deliver a handoff prompt to bring remote GitHub Actions CI to green.

## Phases

- [x] **Phase 1**: Noise cleanup, `AGENTS.md` + `.ai/guidelines/guidelines.md` rewrite, `docs-check` & `docs.yml` alignment.
- [x] **Phase 2**: PHP 8.6, Pest 5.5, latest package updates across `new-service`, `modules/*/*`, `packages/*`, `tools/`, and all 14 app lockfiles (`workspace check` W1–W11 + `composer audit` clean).
- [x] **Phase 3**: Typing upgrades (Tier 0 hygiene & enum drift fixes, Tier 1 neutral chassis DTO/Enum + PHPStan L9 expansion, Tier 2 module Enums/DTOs/casts/`#[\NoDiscard]`).
- [x] **Phase 4**: Pest 5.5 test infrastructure (`TestDatabaseBaseline` via raw `Pdo\Pgsql`, `TokenDatabase`, `RefreshTestDatabase`, `CommittedDatabase` baseline restore, `tools/bin/test`, `service-suites.sh` dedup, `test-vendor.php` per-app flock) & test refactoring to idiomatic Pest 5.5.
- [x] **Phase 5**: Fast CI pipeline (`tools/ci/*`, `.github/actions/*`, `.github/workflows/tests.yml`, `.github/workflows/deep-checks.yml`, `.squawk.toml`, `.github/zizmor.yml`, `tools/tests/ci-contract.py`, `ci-gate.php`, `ci-negatives.sh` B9, `docs/development/ci.md`).
- [x] **Phase 6**: Full local verification, Pint checks, cleanup, local commits (no push), and Russian handoff prompt for remote CI.

## Verification Receipts (2026-12-26)

- **PHP & Static / Workspace / Contracts**: `make check-php && make lint-php` (PHP 8.6.0 OK), `fetch-private --check` (16/16 OK), `docs-check` (OK), `docs-check.sh` (23/23 PASS), `workspace check` (OK), `workspace manifest --check` (OK), `new-service --check` (OK), `sync-cells --check` (14 cells OK), `plan-check` (OK), `naming-lint --strict` (0 violations), `manifest-compile --check` (21 modules OK), `providers-check` (OK), `contracts check` (171 ops, 0 errors), `contracts export --check` (12 OpenAPI, 10 AsyncAPI, 0 errors).
- **Architecture & Typing**: `deptrac analyse --config-file=tools/deptrac/layers.yaml --no-cache` (0 violations, 0 warnings, 0 errors, 3,415 classes), `module-boundary-ratchet.php --baseline-only` (0 violations, 0 baseline pairs), `phpstan-l9.neon` (`[OK] No errors`), `static-arch --self-audit` (48 rules, 0 failed, 0 errors), `target-architecture.php` (17/17 PASS), `isolation` + `isolation-gate.php` (14/14 services PASS, 0 CDA findings across 21 modules).
- **Packages & Locks**: `composer audit --locked` (15/15 apps + tools, 0 advisories), `lock-branch-independence.sh` (`school` 147 pkgs, `admin` 138 pkgs PASS).
- **Tests (Pest 5.5 / PHPUnit 13.4.7 / PG19)**: `test ledger` (1098 files, violations 0), `make test-tools` (12/12, 2.03s), `make test-docker` (1/1, 420 assertions, 0.16s), `packages/kernel` (44/44, 1 deprecated, 0.24s), `packages/wire` (87/87, 1.08s), `packages/testing` (12/12, 0.28s; pgsql 1/1, 0.139s), `packages/sdk` (6/6, 0.11s), `packages/runtime` (166/166, 1.861s; pgsql 34/34, 0.775s), `module Journal` unit parallel (94/94, 1.74s, 28 proc), `module Journal` application (293/293, 125.43s), `service admin boot` (5/5), `service school boot` (4/4), `test-runner.sh` (26/26), `module-independence.sh` (42/42), `service-suites.sh identity` (150/150, `application` deduped).
- **CI & Hygiene**: `ci-contract.py` (8/8 OK, 0.060s), `ci-negatives.sh` (60/60 PASS), `actionlint` (0 warnings/errors across `.github/workflows/*.yml`), `shellcheck-all.sh` (47 scripts OK; `tools/ci/*.sh` clean at `-S warning`), `prod-doctor --strict-compose` (OK), `pint --test` (105 modified PHP files + extensionless `tools/bin/*` passed).
- **Deferred to Next Session**: Push local commits and stabilize remote GitHub Actions (`Tests` / `CI gate`, `Docs`, `Deep Checks`).
