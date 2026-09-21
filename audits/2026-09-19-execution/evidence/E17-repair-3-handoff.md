# E17-repair-3-handoff — полный Feature + F-matrix recapture

## Идентичность

- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → 0)
- Dirty: P16.12 сохранён; E17-repair + repair-2 + repair-3 + этот слой (часы партиций). Не stash/reset/commit.
- E17 **не VERIFIED**. Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → `[]`). P9.2 / P13.3 не Done.
- Repair-3 reviews: Grok [E17-repair-3-review.md](E17-repair-3-review.md) **PASS**; Composer [E17-repair-3-composer-review.md](E17-repair-3-composer-review.md) **PASS**. Эти файлы **не** переписывались.
- TenantSqlGuard **не** менялся. Diff vs HEAD = 0. sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3`. PHPStan baseline **нет**.

## Isolation

Лог: [preflight.txt](E17-repair-3-handoff/preflight.txt).

| Проверка | Факт | Итог |
|---|---|---|
| HEAD | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer ancestor | `8af4a43…` is ancestor | PASS |
| Docker | app/pgsql/redis healthy; PHP **8.5.8**; workers не в ps | PASS |
| `pg_isready` | accepting | PASS |
| Exclusive `edufy_test` | non-idle **0** до Feature и до F-matrix | PASS |
| Wrapper | `env=testing` `db=edufy_test` `disk=testing` root `storage/framework/testing` cache/session/queue array/array/sync `DB_URL=''` | PASS |
| Hosted CI | нет PR | **NOT_RUN** |

PHP в app-контейнере. Тесты: `docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php` **без** голого `--`.

## Полный Feature (до точечного фикса)

`docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php --compact --no-tia --testsuite=Feature`

Лог: [suite-feature.txt](E17-repair-3-handoff/suite-feature.txt).

| Exit | Counts/seed | Итог |
|---:|---|---|
| **2** | **18 failed**, 1 risky, **1329 passed** (5192), 689.43s, seed **1789970960** | **FAIL** (не 0 failed) |

Risky: `SourceContractsTest` без assertion (baseline **E11**). Не маскировался.

### Группа failures (18/18 одна причина)

Все 18: `SQLSTATE[23514]` `no partition of relation "ai_task_payloads"` для `created_at = (2026-09-14 10:00:00+00)`.

| Файл | Count |
|---|---:|
| `tests/Feature/AiCore/HomeworkCheck/HomeworkCheckE2eTest.php` | 15 |
| `tests/Feature/Journal/Homework/HomeworkWorkflowTest.php` | 2 |
| `tests/Feature/Journal/Homework/HomeworkAiCheckConcurrencyTest.php` | 1 |

Корень: `EnsureTaskPartitions::execute()` брал `new DateTimeImmutable('now')` (wall clock, неделя **39** на 2026-09-21) и **игнорировал** `$this->travelTo('2026-09-14')` (ISO неделя **38**). Тесты после `travelTo` вызывали `execute()`, партиция недели 38 не создавалась, insert payload падал. TenantSqlGuard **не** участвовал. Guard **не** расширялся.

## Точечный фикс

`EnsureTaskPartitions` берёт часы через `CarbonImmutable::now('UTC')`, затем строит настоящий `DateTimeImmutable` (семантика `monday this week` как раньше). Регрессия: Pest в `AiCoreSchemaTest` — `travelTo(2026-09-14)` + `execute()` создаёт `ai_task_payloads_y2026_w38`. Без `use DateTimeImmutable` в безымянном Pest (PHP Warning + `failOnWarning` → ложный EXIT 1).

| Файл | sha256 |
|---|---|
| `Modules/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php` | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` |
| `tests/Feature/AiCore/Schema/AiCoreSchemaTest.php` | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` |
| `Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php` | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` (unchanged) |

## Recapture после фикса

| Проверка | Exit | Counts/seed | Итог |
|---|---:|---|---|
| Homework family + schema | **0** | **45 passed** (164), 25.15s, seed **1789972074** | **PASS** |
| F-matrix 71 path | **1** | **0 failed**, 1 risky, **471 passed** (1830), 132.53s, seed **1789972129** | **0 failed**; process **не** green (`failOnRisky` + E11 SourceContractsTest) |
| Pint RUNBOOK `--test` | **0** | remaining **0** | **PASS** (Q02) |
| PHPStan max (после `clear-result-cache`) | **0** | `[OK] No errors` | **PASS** (Q02) |
| Feature full после фикса | — | — | **NOT_RUN** (первый прогон 18 failed; семья закрыта точечно) |
| Hosted CI | — | нет PR | **NOT_RUN** |

Логи: [suite-homework-family.txt](E17-repair-3-handoff/suite-homework-family.txt), [f-matrix.txt](E17-repair-3-handoff/f-matrix.txt), [pint.json](E17-repair-3-handoff/pint.json), [phpstan.txt](E17-repair-3-handoff/phpstan.txt).

F-matrix **не** объявляется EXIT 0: `phpunit.xml` `failOnRisky=true`. Counts 0 failed читаются. Risky не чинился (не FAIL, baseline E11).

## E17 acceptance

E17 остаётся **IN_PROGRESS**, итог **PARTIAL**. Оба review repair-3 PASS; полный Feature на dirty snapshot после clock-fix **не** перегонялся; hosted CI **NOT_RUN**. REOPENED owners не снимать. Нужен review-only на **новых** hashes этого слоя.

## Следующая сессия

Модель и промпт: [NEXT-SESSION.md](../NEXT-SESSION.md).
