# E17-repair-3-handoff — Review (Composer 2.5, review-only)

## Идентичность review

- Reviewer этой сессии: **Composer 2.5** (назначение `stages.json` `review_model` для E17).
- Роль: **review-only**. Продукт, тесты, миграции, `TenantSqlGuard`, PHPStan baseline **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → 0); ветка `feat/edufy-core`; dirty = P16.12 + E17-repair слои + clock-fix + audit evidence.
- Evidence исполнителя: [E17-repair-3-handoff.md](E17-repair-3-handoff.md). Grok review: [E17-repair-3-handoff-review.md](E17-repair-3-handoff-review.md) (**PASS**, не переписывался). Repair-3 reviews: [E17-repair-3-review.md](E17-repair-3-review.md), [E17-repair-3-composer-review.md](E17-repair-3-composer-review.md) — **не** трогались.
- **Verdict утверждений clock-fix + recapture семьи homework: PASS** — hashes, guard, Pint/PHPStan и 4-file Feature-spot подтверждены независимо; корень partition failure согласован с кодом и логом Feature до фикса.
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED** (FINAL-VERIFICATION: полный Feature после clock-fix **NOT_RUN**, F-matrix held, hosted CI **NOT_RUN**).
- P9.2 / P13.3 не Done. REOPENED owners не снимались.

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `pwd` / HEAD | `/home/vostrikov/projects/edufy`; `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer ancestor | `git merge-base --is-ancestor 8af4a43… HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` healthy; PHP **8.5.8** | PASS |
| `pg_isready` | accepting connections | PASS |
| Exclusive `edufy_test` | non-idle **0** (через `run-test-artisan.php` + `pg_stat_activity`) | PASS |
| Wrapper | `env=testing`, `db=edufy_test`, `disk=testing`, root `storage/framework/testing`, cache/session/queue array/array/sync, `DB_URL=''` | PASS |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` **0 байт**; sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | PASS (не ослаблен) |
| `phpstan.neon` | **нет** `baseline` / `ignoreErrors` | PASS |
| Hosted CI | `gh pr list --head feat/edufy-core` → `[]` | **NOT_RUN** |

Тесты: `docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php` **без** голого `--`.

Лог: [E17-repair-3-handoff-composer-review/preflight.txt](E17-repair-3-handoff-composer-review/preflight.txt).

## Hashes (независимо)

| Файл | Ожидание (handoff) | Reviewer `sha256sum` | Итог |
|---|---|---|
| `Modules/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php` | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | совпадает | **CONFIRMED** (3/3) |
| `tests/Feature/AiCore/Schema/AiCoreSchemaTest.php` | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | совпадает | **CONFIRMED** (3/3) |
| `Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php` | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | совпадает; diff vs HEAD **0** | **CONFIRMED** unchanged (3/3) |

HEAD-blob `EnsureTaskPartitions` по-прежнему `new DateTimeImmutable('now', new DateTimeZone('UTC'))`. Working tree: `CarbonImmutable::now('UTC')` → `format` → `DateTimeImmutable` (стр. 18).

## Утверждения исполнителя / Grok vs независимая проверка (Composer)

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Feature full **18 failed**, 1 risky, **1329 passed**, seed **1789970960**, EXIT **2** | [suite-feature.txt](E17-repair-3-handoff/suite-feature.txt) | `grep` по логу: summary **18 failed**, **1 risky**, **1329 passed**, seed **1789970960**; **18×** `no partition` / `2026-09-14 10:00:00+00`; 15+2+1 файла. Полный Feature **не** перегонялся | **CONFIRMED** (лог) |
| Одна группа: wall `DateTimeImmutable('now')` vs `travelTo(2026-09-14)` | handoff + `git show HEAD:…` | HEAD clock = native `'now'`; WT = `CarbonImmutable::now`; регрессия в `AiCoreSchemaTest` `travelTo` + `partitionName` / `pg_class` | **CONFIRMED** |
| Clock: `CarbonImmutable::now('UTC')` | working tree | Read + preflight grep стр. 18 | **CONFIRMED** |
| Homework family **45 passed**, EXIT **0** | handoff seed 1789972074; Grok review 1789972695 | Те же 4 файла: EXIT **0**, **45 passed (164)**, 29.90s, seed **1789974530** | **CONFIRMED** counts + EXIT 0 |
| F-matrix **0 failed** / 1 risky / **471 passed** seed **1789972129** EXIT **1** | [f-matrix.txt](E17-repair-3-handoff/f-matrix.txt) | Не перегонялся (по инструкции) | **HELD** |
| Pint remaining **0** | handoff | RUNBOOK `--test --format=json`: EXIT **0**, `files: []` | **CONFIRMED** (Q02) |
| PHPStan `[OK]` после `clear-result-cache` | handoff | EXIT **0**, `[OK] No errors` | **CONFIRMED** (Q02) |
| Guard не ослаблен; regex OR/union/with | handoff | diff 0; стр. **295** `\\b(or\|union\|with)\\b\|--\|/\*/\|'` | **CONFIRMED** |
| Feature после фикса **NOT_RUN** | handoff | Полный `--testsuite=Feature` в этой сессии **не** запускался | **CONFIRMED** |
| Hosted CI **NOT_RUN** | handoff | `gh pr list` → пусто | **CONFIRMED** |

Независимые логи: [E17-repair-3-handoff-composer-review/](E17-repair-3-handoff-composer-review/) (`preflight.txt`, `pint.json`, `phpstan.txt`, `suite-homework-family.txt`).

## Target checks (reviewer)

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **0** | remaining **0** | **PASS** (Q02) |
| PHPStan max | `clear-result-cache` + `phpstan analyse --no-progress --memory-limit=1G` | **0** | `[OK] No errors` | **PASS** (Q02) |
| Feature spot (clock-fix) | 4 файла: AiCoreSchemaTest, HomeworkCheckE2e, HomeworkWorkflow, HomeworkAiCheckConcurrency | **0** | **45 passed** (164), seed **1789974530** | **PASS** |
| Feature full после фикса | — | — | — | **NOT_RUN** |
| F-matrix 71 path | — | — | held: 0 failed / EXIT 1 / seed **1789972129** | **HELD** |
| Hosted CI | нет PR на `feat/edufy-core` | — | — | **NOT_RUN** |

Feature-spot paths (как Grok):

- `tests/Feature/AiCore/Schema/AiCoreSchemaTest.php`
- `tests/Feature/AiCore/HomeworkCheck/HomeworkCheckE2eTest.php`
- `tests/Feature/Journal/Homework/HomeworkWorkflowTest.php`
- `tests/Feature/Journal/Homework/HomeworkAiCheckConcurrencyTest.php`

## Корни (read-only)

1. **Партиции и frozen time.** Homework-сценарии `travelTo('2026-09-14 …')` затем `EnsureTaskPartitions::execute()` без явного `$now`. На HEAD `new DateTimeImmutable('now')` не читает Laravel test clock → партиция ISO-недели 38 не создавалась → `23514` на insert в `ai_task_payloads` с `created_at` frozen недели. `TenantSqlGuard` не участвовал.
2. **Фикс.** `CarbonImmutable::now('UTC')` согласован с `travelTo`. Регрессия: тест «creates a payload partition for a frozen ISO week…» в `AiCoreSchemaTest.php` (стр. 101–108).

## Findings

| Severity | Finding |
|---|---|
| — | Нет **Blocker** / **Major** по clock-fix на этом snapshot. |
| Minor | Полный Feature process-green после clock-fix **не** доказан (только семья 4 файлов + held pre-fix log 18 failed). Для E17 VERIFIED нужен отдельный прогон или явный PARTIAL с владельцем. |
| Nit | Random seeds отличаются от исполнителя/Grok — ожидаемо; **counts** homework family совпали (**45**). |

## Согласование с Grok handoff-review

[Grok PASS](E17-repair-3-handoff-review.md) на том же HEAD+hashes. Composer независимо воспроизвёл **45 passed EXIT 0**, Pint/PHPStan EXIT 0, **3/3** sha256, guard diff 0. Расхождений по фактам нет.

## Правки reviewer

Только этот файл и каталог `E17-repair-3-handoff-composer-review/`. Продукт / `progress.md` / `CONTINUATION.md` / чужие evidence **не** менялись. Коммита нет.

## Итог

| Объект | Verdict |
|---|---|
| **E17-repair-3-handoff (clock-fix claims)** | **PASS** |
| **E17** (финальная приёмка) | **IN_PROGRESS**, **PARTIAL**, **не VERIFIED** |
| **Hosted CI** | **NOT_RUN** (нет PR) |
| **Hashes clock-fix** | **3/3 CONFIRMED** |
| **TenantSqlGuard unchanged** | **да** (diff 0, sha256 совпал с HEAD blob) |
| **Второй независимый review handoff** | **PASS** (Grok + Composer) |

Следующее по FINAL-VERIFICATION: при необходимости полный Feature после clock-fix, `final-report.md`, hosted CI при появлении PR — вне scope этого gate.
