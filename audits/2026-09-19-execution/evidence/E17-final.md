# E17 final acceptance refresh — Unit/Arch/static/concurrency + F-matrix recount

## Идентичность

- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → exit **0**)
- Dirty: P16.12 + E17-repair слои + clock-fix + audit evidence. Продукт в этой сессии **не менялся**. Не stash/reset/commit.
- E17 **IN_PROGRESS**, **не VERIFIED**. Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → `[]`)
- Repair-3-feature: Grok + Composer review **PASS** (не переписывались)
- REOPENED owners **не** снимались (E10, E13a–E13d, E14a–E14b, E15, E16)

## Isolation

Лог: [E17-final/preflight.txt](E17-final/preflight.txt). Дата: 2026-09-21T08:44:27Z.

| Проверка | Факт | Итог |
|---|---|---|
| Docker / `pg_isready` | app/pgsql/redis healthy; accepting | PASS |
| Exclusive `edufy_test` | non-idle **0** (и 0 other pids) | PASS |
| Wrapper | `env=testing` `db=edufy_test` `disk=testing` `fs_root=.../storage/framework/testing` cache/session array queue sync `db_url=''` | PASS |
| Cached config | нет `bootstrap/cache/config.php` | PASS |
| TenantSqlGuard sha256 | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | **unchanged** (diff 0 vs HEAD и producer) |
| EnsureTaskPartitions | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | held |
| AiCoreSchemaTest | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | held |
| PHP | 8.5.8 в контейнере | PASS |
| Identity discovery | `phpunit.xml` включает `Modules/Identity/tests` | PASS |

## Feature / F-matrix (held, recapture repair-3-feature)

Не перегонялись в этой сессии. Reviews Grok+Composer **PASS**. Логи: [E17-repair-3-feature/](E17-repair-3-feature/).

| Прогон | Exit | Failed | Risky | Passed | Assertions | Seed | Лог |
|---|---:|---:|---:|---:|---:|---:|---|
| Feature `--testsuite=Feature` | **1** | **0** | 1 | **1348** | 5275 | **1789977934** | [suite-feature.txt](E17-repair-3-feature/suite-feature.txt) |
| F-matrix 71 path | **1** | **0** | 1 | **471** | 1830 | **1789979226** | [f-matrix.txt](E17-repair-3-feature/f-matrix.txt) |

Risky: `Tests\Feature\Analytics\SourceContractsTest` (no assertions, E11). `failOnRisky=true` → process **не** green. В логах **нет** `FAILED`.

## Gates этой сессии

| Проверка | Команда | Exit | Counts/seed | Лог | Итог |
|---|---|---:|---|---|---|
| Unit `--testsuite=Unit` | `php scripts/test-artisan.php --compact --no-tia --testsuite=Unit` | **0** | **27 passed** (182), 0.43s, seed **1789980295** | [suite-unit.txt](E17-final/suite-unit.txt) | **PASS** |
| Arch `--testsuite=Arch` | same `--testsuite=Arch` | **0** | **70 passed** (1293), 24.26s, seed **1789980351** | [suite-arch.txt](E17-final/suite-arch.txt) | **PASS** |
| Pint RUNBOOK `--test --format=json` | paths Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php | **0** | remaining **0** (`files: []`) | [pint.json](E17-final/pint.json) | **PASS** |
| PHPStan max | `clear-result-cache` затем `analyse --memory-limit=1G` (`paths: app, Modules`, level max) | **0** | `[OK] No errors` (~4.3s после clear `/tmp/phpstan`) | [phpstan.txt](E17-final/phpstan.txt) | **PASS** |
| Deptrac strict | `--report-uncovered --fail-on-uncovered --no-cache --formatter=json` | **0** | viol **0** / uncovered **0** / allowed **5752** | [deptrac-summary.json](E17-final/deptrac-summary.json) | **PASS** |
| composer validate | `--no-check-publish` | **0** | valid + @dev warnings azguard | [misc-gates.txt](E17-final/misc-gates.txt) | **PASS** |
| plan-lint `--gate all` | `bash scripts/plan-lint.sh … --gate all` | **0** | 0 ERROR / **2 WARN** P0 | misc-gates | **PASS** (Q03) |
| validate.py | `python3 audits/2026-09-19-execution/validate.py` | **0** | 25 stages, 0 errors | misc-gates | **PASS** |
| F03/F05/F14/F19 pest | WebhookConcurrency + LedgerConcurrency + HomeworkAiCheckConcurrency + SchoolJurisdiction | **0** | **8 passed** (102), 24.64s, seed **1789980655** | [concurrency-f03-f05-f14-f19.txt](E17-final/concurrency-f03-f05-f14-f19.txt) | **PASS** |
| F11 two-connection | `php tests/Feature/Clubs/Membership/concurrency.php` после `migrate:fresh` на `edufy_test` | **0** | 1 activated / 1 rejected | [f11-after-fresh.log](E17-final/f11-after-fresh.log) | **PASS** |
| Hosted CI | `gh pr list --head feat/edufy-core` | 0 | `[]` | misc-gates | **NOT_RUN** |
| Clean composer install | — | — | held [E17/composer-clean-install.txt](E17/composer-clean-install.txt) на том же HEAD; `composer.lock` не dirty | — | held |

F11 первый заход без схемы (`org_clubs` missing): DatabaseMigrations в F03/F05/F14 **дропает** таблицы после класса. `migrate --force` на остатке упал (`roles` already exists). Затем wrapper `migrate:fresh --force` при доказанных `env=testing` `db=edufy_test` exclusive=0 → F11 JSON pass.

## F01–F19

Сводка в [final-report.md](final-report.md). Карточные тесты F-matrix **0 failed**; код перечитан независимо (Gate/FinalizeTerm/output/digest/lockForUpdate/RejectAiCheck/EffectiveMarkQuery/beforeExecuting/schedule).

## E17 acceptance

- Feature/F-matrix **0 failed**: да (risky E11, EXIT 1).
- Unit/Arch/static/concurrency: PASS на этом snapshot.
- Hosted CI **NOT_RUN** → **не VERIFIED**.
- Итог: **PARTIAL**.
- Guard **не** менялся.

## Следующая сессия

[../NEXT-SESSION.md](../NEXT-SESSION.md) — Composer 2.5 review-only этого final-report / gates.
