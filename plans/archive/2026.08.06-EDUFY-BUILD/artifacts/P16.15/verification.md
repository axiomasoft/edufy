# P16.15 execution verification

**Item:** P16.15 — Полный test discovery и актуальные инструкции исполнения
**Date:** 2026-09-22
**Parent HEAD:** `7a64b3fb13f402d8d8fb4d18f295d67488786b17`
**Executor:** grok-4.7. Required route is implementation/high. Attested actual is frontier/high (`provider-attestation`; process argv has no `--model`). Live session `providerOptions.modelName` is `grok-4.7-high`. `cli-config.json` `selectedModel` is `composer-2.5` and has no `reasoning_effort`, so the argv/config adapter returned `ROUTE_LAUNCH_MISMATCH`.
**DB:** `edufy_test`, `APP_ENV=testing`, testing disk realpath `/var/www/html/storage/framework/testing`, config cache absent

## Commands

| Command | Result |
|:--|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | exit 0, database `edufy_test` |
| `docker compose exec -T app php -v` | PHP 8.5.8, exit 0 |
| `docker compose exec -T app composer check-platform-reqs` | php 8.5.8 success, exit 0. `composer.lock` platform is `php: ^8.4` |
| `docker compose exec -T app php scripts/test-artisan.php --list-tests` | exit 0. Six Identity methods below, each count 1 |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Arch/ExecutionDiscoveryContractTest.php` plus the two Identity Feature files | **8 passed** (50 assertions), seed `1790098370`, exit 0 |
| `docker compose exec -T app php scripts/test-artisan.php --compact` | **1629 passed** (7460 assertions), seed `1790098459`, duration 1034.47s, exit 0, 0 failed |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | exit 0, Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/pint --test` on `tests/Arch/ExecutionDiscoveryContractTest.php` | passed, exit 0 |
| `vendor/bin/phpstan analyse` on `tests/Arch/ExecutionDiscoveryContractTest.php` | before: 1 error (`foreach.nonIterable` on `DOMXPath::query`); after the iterable guard: 0 errors, exit 0 |
| `bash scripts/check-carry-forward.sh` | GREEN, MISSING 0 |
| `git diff --check` on the changed guideline, strategy, and arch test | exit 0 |

## Acceptance

- `--list-tests` contains these six methods exactly once: `test_revoke_inserts_a_new_row_and_preserves_the_original_grant`, `test_current_consent_is_last_writer_wins_per_scope_without_parent_priority`, `test_school_and_platform_consents_have_distinct_grouping_and_school_scope_requires_a_school`, `test_self_consent_uses_only_a_caller_supplied_age_threshold`, `test_it_implements_all_child_account_creation_modes`, `test_parent_self_service_links_existing_parent_and_child_accounts`.
- The same full `--compact` run executed all six (`Identity.Tests.Feature.Consents.AppendOnlyConsentServiceTest` four cases, `Identity.Tests.Feature.Onboarding.SettingsSchoolOnboardingServiceTest` two cases) and both new contract cases. JUnit failures 0.
- `phpunit.xml` Feature suite lists `Modules/Identity/tests` once, beside `Modules/Contingent/tests` and `Modules/Clubs/tests`. That directory entry was already present at parent HEAD (`8af4a43`). This item adds the regression that keeps it there.
- `docs/05_AI/guidelines/subagents-and-workflows.md` no longer requires host `php8.4`, no longer forbids Pest, and no longer says PHPStan is absent or that migrations must not be added. The execution entry is `scripts/test-artisan.php` and `scripts/run-test-artisan.php` inside the `app` container. `docs/03_Dev/Test_Strategy.md` section 9 names the same entry. CI is not introduced here.

## Digests

| Path | sha256 |
|:--|:--|
| `docs/05_AI/guidelines/subagents-and-workflows.md` | `044c2fe24ff874695a32922bcca50214ff45116eafe5be242075f6fcd7d51c3a` |
| `docs/03_Dev/Test_Strategy.md` | `b085d0533439199b2526bbedd0b02464ba766a51d1cd89cc55125c013084bd96` |
| `tests/Arch/ExecutionDiscoveryContractTest.php` | `d500e3d9ccaa6ade762927649cc8a1124290d48df2befefa59f5f9c21a7c3d90` |
| `phpunit.xml` | `965cc68c5f58497ba5b09ad59c4d9759c34b44c5be5d43b658f7be9d2cf21685` (unchanged) |

## Remainder

Generated `.claude/agents/*` cards still mention host `php8.4 artisan test`. Their edit policy is generated-core, and they are outside this item's Files. The guideline now states that those cards do not set the execution command. CI stays with P16.16. Dirty `tests/Pest.php` (pcov restarter and no-effect `use` warning) was already in the worktree and was not edited. Strict analyser zero for the whole product stays with P16.12, P16.13, and P16.16. This suite exit 0 is the current compact run, not that later gate.
