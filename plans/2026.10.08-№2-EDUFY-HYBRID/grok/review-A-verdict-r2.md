# Ревью волны A — повторная проверка (раунд 2)

Ревьюер: независимая проверка (Claude Sonnet 5.5), 2026-10-10. Ветка `feat/edufy-hybrid-2026-10-08`,
прошлая проверка `b6c6e715`, сейчас `00242dc5`. Область — только находки F1–F7 из
[review-A-verdict.md](review-A-verdict.md). Всё запускалось на свежем клоне, в tools-контейнере (PHP 8.5),
на одноразовых PG16; dev `.env` и dev БД не трогались. Пины `fetch-private`: azguard `fb89b1b3`, chatom `8d6b2ac0`.

## 1. Вердикт

| Точка | Вердикт |
|---|---|
| **A2.5** | accepted |
| **A5.2** | accepted по коду; needs_changes только из-за Actions |
| **Волна A** | accepted по коду; needs_changes только из-за Actions |

Единственная причина needs_changes — нет зелёного прогона блокирующего CI. Это инфраструктура аккаунта, не код.

## 2. F1–F7

| # | Вердикт | Доказательство |
|---|---|---|
| F1 | closed | Guard регистрируется в `RuntimeServiceProvider::registerSqlGuards` у 14 из 14 сервисов со схемой; admin — BFF без схемы и БД (component-тест: `getPdo()` бросает). Реестры читаются: `TenantSqlCarrierPolicies` (rule и nullable scope), `TenantSqlOwnerExemptionRegistry`, `ScopeAncestryLeases` (SchoolOrg `org_schools`, Government `org_regions`); все 19 nullable-таблиц старого списка зарегистрированы владельцами. Отключение только между `MigrationsStarted` и `MigrationsEnded` своего приложения, тест `RuntimeTest` «denied / allowed / denied». Негативный тест в каждом сервисе: `ServiceComponentTestCase::test_tenant_sql_guard_denies_raw_and_foreign_school_sql`, component 15/15 по 7 тестов. |
| F2 | closed | `StateMachinePort` = `NamedStateMachine` везде; `container-sweep.known.json` пуст; sweep 15/15, `binding=0`. `ActivateEnrollment`, `ExpulsionProcessHandler`, `ClassifyRelocation`, `JournalEvents` в school резолвятся. |
| F3 | closed | `isolation` + `isolation-gate`: 15/15, все exit 0 (school тоже). |
| F4 | closed по коду | `ci-gate` + `tools/tests/ci-gate.php`; `ci-negatives` 45/0; `continue-on-error` нет (только комментарии). Независимо: success → 0; failure / skipped / cancelled вне правила → 1; skip `isolation`/`service-suites` при `any=false` → 0. |
| F5 | closed | Модули из `apps/<s>/service.json`; 6 негативов B1 (пустой отчёт, чужое имя сервиса, потерян модуль, нет phpstan, 0 файлов, нет манифеста). |
| F6 | closed | Контроль «gate school проходит до пробы» + `unknown_class_refs=[1-9]`. |
| F7 | closed | Убрал `Contingent:unit` из `suites_absent` → `failed`, exit 1. `test-runner.sh` N10b/N10c. |

### Собственная проба F1

Raw SQL (`select`, `update`, `delete`; без tenant и с чужим school) на реальных таблицах:
school `idt_enrollment_orders`, academy `org_club_members`, community `msg_channel_meta`, ai `ai_tasks`.
8 из 8 запросов отклонены `LogicException` в каждом из 4 сервисов. Контроль: с закомментированным
`registerSqlGuards()` в vendor-копии runtime проба и штатный тест падают («guard let through»).

### Блокер Actions (не код)

Run `37990922425`, head `00242dc5`: у всех jobs `runner_id=0`, `steps=0`. Аннотация check-run:
*«The job was not started because recent account payments have failed or your spending limit needs to be
increased»*. Те же мгновенные падения на `main` (schedule/push); последний рабочий прогон на `main` — 2026-10-03.
PR #14: `OPEN`, `isDraft=true`, не смержен.

## 3. Цифры (все совпали с заявленными)

| Проверка | Результат |
|---|---|
| isolation + gate | 15/15 |
| container sweep | 15/15, known 0 |
| `ci-negatives` | 45/0 |
| workspace negatives | 17/0 |
| contracts | 215 ops, 14 owners, 43 events, errors 0; negatives 20/0 |
| service-suites | 108 (69 passed, 33 no-tests, 6 skeleton, 0 failed) |
| db-clean-install | 36/0; матрица 824/824 |
| deptrac | 0 нарушений (uncovered 5183, allowed 4775) |
| test-runner | 20/0 |
| module-independence | 42/0 |
| ledger | 455 файлов, moved 17, obsolete 19, pending 398, replaced_by 21, violations 0 |
| package pgsql | runtime 9/9, testing 1/1 |
| chassis phpunit | kernel 19, runtime 24, testing 11 |
| static-arch / pint | 8/0; 3177 файлов PASS |
| install-rerun (хост) | 18/0 |

## 4. Остаточные замечания (не блокеры, новых находок нет)

- R-1. Флаг `migrating` в `RuntimeServiceProvider` сбрасывается только по `MigrationsEnded`. Если миграция упала
  внутри процесса (например, `RefreshDatabase` в тестах), guard остаётся выключенным до конца процесса.
  В продакшене `migrate` завершается вместе с процессом. Тест этот случай не покрывает.
- R-2. `scanned_php_files` в `isolation-gate` считает PHP-файлы во входных путях phpstan, а не разобранные
  phpstan'ом. Для F5 достаточно; записать в предел проверки.
- R-3. sweep `ai`: `unloadable=2` — `Prompts/homework_check.php`, `Prompts/crisis.php` (файлы-данные, классов нет). Безвредно.
- R-4. `install-rerun.sh` рассчитан на хост (как в CI); в контейнере с tmpfs `/tmp` падает.

## 5. Обязательно до B1.1

1. Снять блокер Actions: биллинг и spending limit аккаунта `axiomasoft` (действие владельца).
2. Один зелёный прогон Tests на PR #14 (A5.2-5). Merge запрещён.
3. `CI gate` — единственный required check на `main`.
4. Сверить счётчики первого прогона на раннере с §3. С 2026-10-19 `ubuntu-latest` переезжает на Ubuntu 26.
5. Контракт владельца для `AccountRetentionClock` и `LifecycleSchoolDirectory` (пока `Unavailable`, `pending:B4.2`).
6. В B1.1: owner-local `EventBus`/`EventRegistry`/`AuditPort`; роли из образа с БД под runtime LOGIN и
   `QUEUE_CONNECTION=database`; пустой `container-sweep.known.json` на каждой итерации.
