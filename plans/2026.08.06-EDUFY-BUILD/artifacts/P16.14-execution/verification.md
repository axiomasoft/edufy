# P16.14 execution verification

**Item:** P16.14 — SQL guard: ограниченный кэш metadata и owner-регистрация
**Date:** 2026-09-22
**Parent HEAD:** `7e040521aa4bb83e314af9eadf0415012df78623`
**Executor:** grok-4.7. Required route is implementation/high. Attested actual is frontier/high (`provider-attestation`; process argv has no `--model`).
**DB:** `edufy_test`, `APP_ENV=testing`

## Commands

| Command | Result |
|:--|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | exit 0, database `edufy_test` |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Platform/Tenancy/TenantSqlGuardMetadataTest.php tests/Arch/TenantSqlGuardMetadataSeamTest.php` | **10 passed** (29 assertions), seed `1790096633`, exit 0 |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Platform` | **106 passed** (807 assertions), seed `1790096099`, duration 412.31s, exit 0 |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache` | exit 0, files with violations 0 |
| `vendor/bin/pint --test` on the changed PHP paths | passed |
| `docker compose exec -T app vendor/bin/phpstan analyse` on the changed PHP paths | 0 errors |
| `bash scripts/check-carry-forward.sh` | GREEN, MISSING 0 |
| `git diff --check` on the changed PHP paths | exit 0 |

## Acceptance

- Three `users` reads after warmup do not repeat `pg_catalog` / `information_schema.columns` probes (0 probes).
- `COMMENT ON TABLE users` invalidates the connection cache; the next probe runs again.
- Cache key is connection, schema (`search_path`), and table. Missing `search_path` throws and does not cache.
- Entry count stays at 128 after 133 distinct table lookups.
- Worker school A, then school B, then an exception inside `runForSchool`, then no context: `schoolId()` throws.
- Raw `idt_school_enrollments` access outside Eloquent and registered owners still throws.
- Files and Contingent register the same narrow exemptions through `TenantSqlOwnerExemptions`. `TenantSqlGuard` no longer names those modules.
- DDL (`alter`/`drop`/`create`/`truncate`/`comment`/`reindex`) and lifecycle commands `erasure:run` / `retention:purge` flush the cache. `MigrationsEnded` still flushes it.

## Remainder

The task-package journal reader needed a local waiver so D249 historical friction rows and omitted neutral fields do not block append. That edit is in the swissknifeman task package, not in this product commit.
