# P16.16 execution verification

**Item:** P16.16 — Свод доказательств устранения 26 находок
**Date:** 2026-09-23
**HEAD:** `c607147c8937a054f8e063a50eef63dfbe9c70df`
**Run:** `d40af9ac34085213069e7ea3bbfb9ce6acc3056aae716ba31315534907792220`
**Route:** required implementation/high; admitted actual frontier/high (`grok-4.7`, `provider-config`, `cursor-cli-config-v1`)
**DB:** `edufy_test`, PostgreSQL 16.14, `APP_ENV=testing`. Guard in `scripts/run-test-artisan.php` exited 0 (name ends with `_test`, testing disk, no config cache).
**Verdict:** not green. The 26 findings are bound to owner commits below. The strict local gates on this state are not all exit 0. Item is not closed.

D250 rows applied: P16.10–P16.16 reconciliation by owner; full Feature is a live measurement, not a reused earlier GREEN; NOT_RUN is not PASS. Hosted CI is a separate carrier and is not attached to this SHA.

## Measured state

The prescribed `docker compose exec` bind-mounts the working tree. That tree has foreign uncommitted product edits (73 paths under Modules/tests/config plus untracked Marketplace/AiCore files). Preimage: `preimages/git-status-porcelain.txt`, `preimages/dirty-diff-stat.txt`, `preimages/dirty-worktree.diff.gz`.

The four suite failures and the 37 PHPStan rows are on paths that match HEAD. They are not explained by the foreign overlay. Uncommitted migrations `2026_09_21_160010`–`160030` are already applied in `edufy_test`; they are not the FK parents of the three schema failures.

This measurement is therefore not one clean commit. A hosted-CI run cannot be bound to it.

## Commands

| Command | Exit | Result |
|:--|--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Guard passed. `db:show` database `edufy_test`. |
| `docker compose exec -T app php scripts/test-artisan.php --compact` | 2 | **4 failed, 1629 passed** (7480 assertions), seed `1790147974`, duration 1133.13s. Summary does not report risky. Raw log: `suite.txt`. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | `file_errors` 37, all `edufy.tableOwnership.dynamic`. Identical to `artifacts/P16.13/phpstan-after.json`. Before/after for this item: 37 → 37, added 0, removed 0. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 0 | Violations 0, Uncovered 0, Errors 0, Allowed 6481. |
| `docker compose exec -T app vendor/bin/pint --test --format=json` on `Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | 1 | Three committed files: `tests/Feature/Government/Invariants/Inv83JurisdictionHistoryTest.php`, `tests/Feature/Government/Invariants/Inv82NoPiiTest.php`, `tests/Feature/Government/ContingentSnapshotTest.php`. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`. Archive drift (CHANGED/MOVED/RENAMED) is pre-existing and not a missing canon file. |
| `git diff --check` | 2 | Trailing whitespace in foreign dirty files `artifacts/P13.2-execution/verification.md`, `P13.3`, `P13.4`, `P9.2`. Not introduced by this item. |
| `gh run list --commit c607147c8937a054f8e063a50eef63dfbe9c70df` | 0 | Empty. Branch `feat/edufy-core` is ahead of origin by 24. Hosted CI for this SHA is **NOT_RUN**. |

## 26 findings

Owner, commit, and regression for each ID are in `findings/remediation-verification-2026-09-15.md`. Package 1 and package 2 are not reassigned. P16.1 still has no scoped write-site receipt; `358761e` is only the bulk commit that first contains the migration files. That gap is not filled with an invented allow.

## Suite failures (returned to their owners)

| Test | Cause | Owner |
|:--|:--|:--|
| `Tests\Feature\Contingent\Invariants\WritePathContractTest` | `PlatformBanStaffMembershipWriter.php` is reported as a direct write. The file was introduced by P16.12 commit `5c76fc4`. | P16.12 / Contingent write-path contract. Not an allowlist change. |
| `Tests\Feature\Billing\Schema\BillingSchemaTest` | `drop table bil_payments` fails: `mkt_purchases_payment_id_foreign` still depends on it. | Marketplace FK / Billing schema rollback. |
| `Tests\Feature\AiCore\Schema\AiCoreSchemaTest` | `drop table ai_recommendations` fails: `jrn_parent_digest_latest_recommendation_id_foreign`. | Journal digest FK / AiCore schema rollback. |
| `Tests\Feature\ContentStudio\KbSchemaTest` | `drop table cnt_modules` fails: `ai_sessions_cnt_module_id_foreign`. | AiCore session FK / ContentStudio schema rollback. |

## Classification of the remainder

| Remainder | Class | Claim |
|:--|:--|:--|
| 26 owner repairs listed above | Product evidence, commit-bound | Bound. Not re-proved as a fresh green suite in this run. |
| 37 `edufy.tableOwnership.dynamic` | Tool limit of the ownership rule. Same rows as P16.13: partition DDL, `class-string` purge/update, and other non-constant write targets. Rule, allowlist, suppression, and baseline were not changed. | Not PHPStan max 0. Not a false-positive waiver. |
| Pint, 3 Government tests | Format debt on committed tests | Not Pint 0. |
| 4 suite failures | Product/schema regressions on HEAD | Not a green Feature gate. 0 risky is only what the summary omitted; failed is 4. |
| Hosted CI (`.github/workflows/tests.yml`) | External release-gate | **NOT_RUN** for this SHA. Not PASS. |
| External delivery, antivirus, load, HTTP/UI | Out of this item | Not measured. Not claimed. |

Phase audit was not started. P0–P6 were not reopened.
