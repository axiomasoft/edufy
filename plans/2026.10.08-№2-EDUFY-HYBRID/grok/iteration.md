# A-review-fix (раунд 2) — исправления по независимому ревью волны A (`review-A-verdict.md`)
base: b6c6e715def4ac6eec780d89cb28334552722dcd  коммиты: A = pint mass reformat, B = R1/R2 (SHA — `results/A-review-fix.json` → `commits`)  status: ready_for_review
Решения владельца (Дмитрий, 2026-10-09): **R1 принято**, **R2 принято**, **pint** — один отдельный коммит массового форматирования, затем pint на всём коде в CI;
**draft PR** в `main` разрешён (не мержить, не переводить в ready). Статус `done` не ставится; повторное ревью — только по F1–F7. B1.1 не начиналась.

## Находки
| ID | Статус | Факт |
|---|---|---|
| F1 | **fixed** | generic `TenantSqlGuard` + `TenantSchoolColumnMetadataCache` + `ScopeAncestrySqlGuard` + регистрация `StateMachineSqlGuard` в `packages/runtime`, включаются `RuntimeServiceProvider` в каждом сервисе со схемой (14), приостановлены только между `MigrationsStarted…MigrationsEnded`; доменные ветки — у владельцев (Platform, Clubs, AiCore, Billing, ContentStudio, Notifications, Social, Messenger, Moderation, Analytics, Showcase, SchoolOrg, Contingent, Government) через kernel-реестры, guard их читает; W3 + static-arch запрещают доменные имена в chassis. `SettingsAncestrySqlGuard` удалён из platform (generic-часть в runtime по R1) |
| F2 | **fixed** | `NamedStateMachine` → `Edufy\Runtime\StateMachine`, `StateMachinePort` привязан во всех 15 сервисах; sweep нашёл 2 настоящих пробела school → именованные Unavailable (`pending:C1.1`, `pending:B5.1`); sweep 15/15, binding 0, `container-sweep.known.json` = 0 записей (непустой = FAIL) |
| F3 | fixed (раунд 1) | свежий clone: composer install ×15, isolation+gate 15/15 |
| F4 | fixed в коде; **прогон blocked (внешнее)** | `ci-gate` + негативы B9; GitHub Actions: draft PR #14 (https://github.com/axiomasoft/edufy/pull/14) открыт; run 37988884854 — все jobs завершены за 2 с без runner (steps=[], runner_id=0), так же падает **каждый** run репозитория с 2026-10-03, включая main. Причина на уровне аккаунта/организации (billing / spending limit / политика Actions); текст аннотации токеном не читается (403). Нужен владелец. |
| F5, F6 | fixed (раунд 1) | gate из `service.json`; позитивный контроль B1 |
| F7 | fixed (раунд 1) | пустой discovery не-skeleton = failed, кроме `suites_absent` |
| pint | fixed | коммит A: весь код по laravel preset (корневой `pint.json`, `php_unit_method_casing` выключен — он переименовывал хуки `ModuleTestCase`); CI `pint --test` на всём коде |

## Задачи
| Задача | Статус | Критерий «Готово» (факт) |
|---|---|---|
| T3 | done | (a) R2 выполнено; (b),(c) — раунд 1 |
| T4 | done | sweep 15/15 exit 0, known 0 |
| T5 | done | SchoolOrg `RawSchoolSqlGuardTest` (org_classes): с выключенными guards 3/3 красные, с guards 3/3 зелёные; component-тест tenant guard во всех 15 сервисах; legacy `TenantSqlGuardMetadataTest` → `packages/runtime/tests-pgsql` (9 тестов) + platform-часть (3 теста, `pending:B4.1` → `moved`); W3 = 0; isolation 15/15 |
| T7 | **blocked (внешнее)** | draft PR #14 открыт (не мержить); jobs не стартуют на GitHub (см. ниже) |
| T9 | done | wave-A-summary §3/§4/§7, review-A §2/§3/§4; правила §6 ревьюера внесены в 02-B/03-C/04-D и review.md |

checks (основное дерево, `storage/hybrid/ARF2/logs/b2`): | команда | exit | counts |
|---|---|---|
| `workspace check` / `manifest --check` | 0 / 0 | OK |
| `workspace-negatives.sh` | 0 | 17/0 (+2 W3 chassis) |
| `contracts check` / negatives / doubles | 0 / 0 / 0 | 215 ops, 43 events, 5764 размечено, consumer ports 559, errors 0 / 20/0 |
| wire phpunit | 0 | 13 тестов, 819 assertions |
| chassis phpunit kernel / runtime / testing | 0 | 19 / 24 (66 assertions) / 11 |
| `test package runtime\|testing --suite pgsql` | 0 | 9/9, 1/1 |
| deptrac | 0 | violations 0, skipped 1673, uncovered 5183, allowed 4775 |
| static-arch | 0 | 8 правил, 0 failed |
| pint (весь код + tools/bin) | 0 | 3177 + 13 файлов |
| isolation + gate ×15 | 0 | 15/15 |
| ci-negatives | 0 | 45/0 |
| test ledger | 0 | 455: moved 17, obsolete 19, pending 398, replaced_by 21; violations 0 |
| test-runner / module-independence | 0 / 0 | 20/0 / 42/0 |
| service-suites ×15 | 0 | 108 suites: passed 69, no-tests 33, skeleton 6, failed 0 |
| db-clean-install | 0 | 36/0; матрица 824/824 |
Свежий clone 609f99e2 (`results/A-review-fix.json` → `fresh_clone`): composer install 20/20; все проверки выше с теми же counts и exit 0 (isolation+gate 15/15, sweep 15/15 known 0, service-suites 108/69/33/6/0, db-clean-install 36/0, ci-negatives 45/0, test-runner 20/0, module-independence 42/0, ledger 0 violations).
Образ school после T3a/T5: inventory 85 пакетов / 5400 классов / 0 нарушений; роли 4/4 (без БД — предел F9); `edufy/base:runtime` = bc100dcac3c6; образ удалён.

blocked: зелёный прогон Actions — GitHub Actions: draft PR #14 (https://github.com/axiomasoft/edufy/pull/14) открыт; run 37988884854 — все jobs завершены за 2 с без runner (steps=[], runner_id=0), так же падает **каждый** run репозитория с 2026-10-03, включая main. Причина на уровне аккаунта/организации (billing / spending limit / политика Actions); текст аннотации токеном не читается (403). Нужен владелец.
not_run: роли из образов с БД под runtime LOGIN и образы 14 сервисов кроме school — B1.1/D3.1 (теперь в «Готово» этих итераций).
decisions_needed: порты platform `AccountRetentionClock` (данные identity) и `LifecycleSchoolDirectory` (данные school) — нет межсервисного контракта (README §2.4); сейчас Unavailable `pending:B4.2`.
rollback: `git revert` коммита B, затем коммита A (форматирование); БД/образы не затронуты (одноразовые).

## Повторное ревью r2 (`review-A-verdict-r2.md`, 9e183204) и раунд 3 (2026-10-10)
Вердикт: **F1–F7 closed**; A2.5 accepted; A5.2 и волна A accepted по коду. needs_changes только из-за **A5.2-5** (зелёный прогон Actions) — open, **blocked_external**, причина — биллинг аккаунта («recent account payments have failed or your spending limit needs to be increased»), действие владельца. Цифры — r2 §3.
**B1.1 не начинать**, пока нет зелёного прогона Tests на PR #14 **и** явного «go» владельца.
Раунд 3 (остаточные замечания r2): R-1 — guard снова включается после упавшей миграции (окно, открытое Migrator'ом, живёт только пока Migrator есть в стеке вызовов); тест `RuntimeTest::test_tenant_guard_comes_back_after_a_failed_migration`, тест «denied / allowed / denied» не изменён. R-2 — предел `scanned_php_files` описан в `tools/tests/isolation-gate.php` и `tools/bin/isolation` (логика не менялась). R-3/R-4 — без действий. Факты — `results/A-review-fix.json` → `round3`.
