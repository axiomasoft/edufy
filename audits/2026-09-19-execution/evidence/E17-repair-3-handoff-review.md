# E17-repair-3-handoff — Review (Grok 4.6 · high, review-only)

## Идентичность review

- Reviewer этой сессии: **Grok 4.6 · high** (handoff/clock-fix). Назначение `stages.json` `review_model` для E17 — Composer 2.5; тот шаг **ещё не** выполнен на этом слое.
- Роль: **review-only**. Продукт, тесты, миграции, TenantSqlGuard, PHPStan baseline **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → 0); ветка `feat/edufy-core`; dirty = P16.12 + E17-repair слои + clock-fix + audit evidence (этот review).
- Evidence исполнителя: [E17-repair-3-handoff.md](E17-repair-3-handoff.md) + логи [E17-repair-3-handoff/](E17-repair-3-handoff/). Не переписывались E00–E16, [E17.md](E17.md), [E17-review.md](E17-review.md), [E17-repair-2-review.md](E17-repair-2-review.md), [E17-repair-3-review.md](E17-repair-3-review.md), [E17-repair-3-composer-review.md](E17-repair-3-composer-review.md).
- Repair-3 reviews остаются **PASS** (Grok + Composer) на своём scope; этот review — только hashes clock-fix.
- **Verdict утверждений исполнителя (clock-fix + recapture семьи): PASS.**
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED.** Полный Feature после фикса **NOT_RUN**. Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → `[]`). Нужен Composer 2.5 на **том же** HEAD+hashes.
- P9.2 / P13.3 не Done. REOPENED owners **не** снимались.
- Среда: Serena MCP резолвил пути в `swissknifeman`, не `edufy` (`FileNotFoundError`). Код читался напрямую. Это дефект среды, не skip проверки.

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `pwd` / HEAD | `/home/vostrikov/projects/edufy`; `git rev-parse HEAD` = `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer | `git merge-base --is-ancestor 8af4a433d8dc184d9deaf2128570882c71b85e85 HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` **healthy**; PHP **8.5.8** | PASS |
| `pg_isready` | accepting connections | PASS |
| Exclusive `edufy_test` | non-idle **0** до Feature-spot | PASS |
| Wrapper | `run-test-artisan.php tinker --execute`: `env=testing`, `db=edufy_test`, `disk=testing`, `root=/var/www/html/storage/framework/testing`, cache/session/queue = array/array/sync, `DB_URL=''` | PASS |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` = **0 байт**. sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` = HEAD blob | PASS (не ослаблен) |
| `phpstan.neon` | level max, paths `app`+`Modules`, include только Larastan; **нет** `baseline` / `ignoreErrors` | PASS |
| Hosted CI | retry `gh pr list --head feat/edufy-core` → `[]` | **NOT_RUN** |

PHP в app-контейнере. Тесты: `docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php` **без** голого `--`.

Лог: [E17-repair-3-handoff-review/preflight.txt](E17-repair-3-handoff-review/preflight.txt).

## Hashes (независимо)

| Файл | sha256 | Итог |
|---|---|---|
| `Modules/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php` | `8fea68d5838b466673dcd883f66b786be08899e94cfb4aae1e30c5a2be455804` | **CONFIRMED** = handoff |
| `tests/Feature/AiCore/Schema/AiCoreSchemaTest.php` | `a141bbee3397d03e25a0e5e5c472bdbaeff87c03d3c7c5b91253a5993e0433d2` | **CONFIRMED** = handoff |
| `Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php` | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` | **CONFIRMED** unchanged vs HEAD |

`git diff HEAD --stat` clock-fix: `EnsureTaskPartitions.php` 4± / `AiCoreSchemaTest.php` +13/−1.

HEAD-blob `EnsureTaskPartitions` всё ещё `new DateTimeImmutable('now', new DateTimeZone('UTC'))`. Working tree: `CarbonImmutable::now('UTC')` → format → настоящий `DateTimeImmutable` (семантика `monday this week` сохранена).

## Утверждения исполнителя vs независимая проверка

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Feature full **18 failed**, 1 risky, **1329 passed**, seed **1789970960**, EXIT **2** | [suite-feature.txt](E17-repair-3-handoff/suite-feature.txt) | Разобран лог (ANSI): **18** `FAILED`; **18×** `no partition of relation "ai_task_payloads"` на `created_at = (2026-09-14 10:00:00+00)`; TenantSqlGuard **0**; файлы 15+2+1. Не перегонялся полный Feature | **CONFIRMED** (лог; полный suite **не** recapture) |
| Одна группа: wall-clock `DateTimeImmutable('now')` vs `travelTo(2026-09-14)` | handoff + код | Homework `beforeEach` `travelTo` + `seedAiTaskLifecycle()` → `EnsureTaskPartitions::execute()`. PHP: frozen Monday = **ISO W38**; wall 2026-09-21 = **W39**. Carbon test now, нативный `'now'` — нет | **CONFIRMED** |
| Clock: `CarbonImmutable::now('UTC')` | working tree | Diff vs HEAD: одна строка часов + import Carbon / −DateTimeZone | **CONFIRMED** |
| Homework family **45 passed EXIT 0** seed 1789972074 | [suite-homework-family.txt](E17-repair-3-handoff/suite-homework-family.txt) | Independent те же 4 файла: EXIT **0**, **45 passed (164)**, 27.22s, seed **1789972695** | **CONFIRMED** counts; новый seed; **свой** EXIT 0 (у исполнителя в логе не было строки `EXIT:`) |
| F-matrix **0 failed** / 1 risky / **471 passed** seed **1789972129** EXIT **1** | [f-matrix.txt](E17-repair-3-handoff/f-matrix.txt) | Лог: 0 failed, RISKY `SourceContractsTest` без assertion, `phpunit.xml` `failOnRisky=true`. Не перегонялся | **CONFIRMED** counts + EXIT 1; **HELD** recapture |
| Pint remaining **0** | [pint.json](E17-repair-3-handoff/pint.json) | Independent RUNBOOK `--test --format=json`: EXIT **0**, `files: []` | **CONFIRMED** (Q02) |
| PHPStan `[OK]` после `clear-result-cache` | [phpstan.txt](E17-repair-3-handoff/phpstan.txt) | `clear-result-cache` → `/tmp/phpstan`; analyse max: EXIT **0**, `[OK] No errors`. Baseline нет | **CONFIRMED** (Q02) |
| Guard sha256 `c50925a3…` unchanged | handoff | `sha256sum` = HEAD blob; diff 0 байт; `\b(or\|union\|with)\b|--|/*/'` на стр. 295 | **CONFIRMED** |
| Feature после фикса **NOT_RUN** | handoff | В этой сессии полный `--testsuite=Feature` не запускался | **CONFIRMED** |
| Hosted CI **NOT_RUN** | handoff | `gh pr list` → `[]` | **CONFIRMED** |

Независимые логи: [E17-repair-3-handoff-review/](E17-repair-3-handoff-review/).

## Target checks (reviewer)

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK `--test --format=json` | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **0** | remaining **0** (`files: []`) | **PASS** (Q02) |
| PHPStan max (после `clear-result-cache`) | `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **0** | `[OK] No errors` | **PASS** (Q02) |
| Feature spot (clock-fix) | `php scripts/test-artisan.php --compact --no-tia` + AiCoreSchemaTest + HomeworkCheckE2e + HomeworkWorkflow + HomeworkAiCheckConcurrency | **0** | **45 passed** (164), 27.22s, seed **1789972695** | **PASS** |
| Feature full после фикса | — | — | — | **NOT_RUN** |
| F-matrix | — | — | held seed **1789972129** 0 failed / EXIT 1 | **HELD** |
| Hosted CI | `gh pr list --head feat/edufy-core` → `[]` | 0 | нет PR | **NOT_RUN** |

## Корни

### 1. Часы партиций — travelTo

`tests/Feature/AiCore/Lifecycle/support.php` `seedAiTaskLifecycle()` вызывает `EnsureTaskPartitions::execute()` без `$now`. Homework-тесты в `beforeEach` делают `$this->travelTo('2026-09-14 10:00:00 UTC')`, затем seed. Laravel `travelTo` ставит `Carbon::setTestNow`; `new DateTimeImmutable('now')` это игнорирует и берёт стену (на дату review — неделя **39**). Insert payload с `created_at` frozen недели **38** → PostgreSQL `23514` no partition. Guard не участвовал.

Фикс: `$now ??= new DateTimeImmutable(CarbonImmutable::now('UTC')->format('Y-m-d H:i:sP'))`, затем прежний `modify('monday this week')`. Independent Pest с `travelTo` + `pg_class` partition для `2026-09-14` прошёл внутри 45 passed.

### 2. TenantSqlGuard — не ослаблен

Diff vs HEAD пуст. sha256 совпал с HEAD blob и с repair-3 reviews. Allowlist Arch в этом слое не расширялся.

### 3. Schema regression

Новый кейс в `AiCoreSchemaTest`: frozen ISO week ≠ wall week. `partitionName` получает `CarbonImmutable` (подтип `DateTimeImmutable`) — отдельный `use DateTimeImmutable` в Pest не нужен (handoff про warning `failOnWarning` согласован с текущим кодом). PDO `DELETE FROM ai_tasks` в том же файле — слой **E17-repair-2**, не clock-fix ([E17-repair-2-review.md](E17-repair-2-review.md)).

### 4. F-matrix EXIT 1 — не маскировался

`failOnRisky=true` + `SourceContractsTest` без assertion (baseline E11). Исполнитель не объявил process-green. Лог подтверждает 0 failed и RISKY.

## Findings

| Severity | Finding |
|---|---|
| **Blocker** (этап E17, не продукт clock-fix) | E17 acceptance: Composer 2.5 review этого слоя **NOT_RUN**; полный Feature после фикса **NOT_RUN**; hosted CI **NOT_RUN**. VERIFIED запрещён. |
| Minor | Полный `--testsuite=Feature` после clock-fix не доказан. Семья 18 бывших failed закрыта точечно (45 passed); остальной Feature на dirty snapshot после фикса неизвестен. |
| Nit | Roundtrip `CarbonImmutable::now('UTC')->format(...)` → `DateTimeImmutable` вместо `createFromInterface`. Поведение на frozen week доказано тестом. |
| Nit | Serena MCP в этой сессии смотрел `swissknifeman`, не `edufy`. На verdict не влияет. Первый `gh pr list` упал сетью; retry дал `[]`. |

Нет Major/Blocker в **продукте** clock-fix. 18 Feature-fail по партициям закрыты на семье.

## Что confirmed / held / регрессия

**Confirmed:** hashes 3/3; Guard не ослаблен; Q02 Pint remaining 0; PHPStan `[OK]` без baseline; Feature-spot 45 passed EXIT 0 (seed 1789972695); корневая причина 18 failed = missing `ai_task_payloads` W38; ISO W38 vs W39; hosted CI нет PR.

**Held:** полный Feature после фикса; F-matrix recapture (counts 1789972129); Deptrac; plan-lint; Arch/Unit этого слоя (не требовались промптом).

**Регрессия vs repair-3 PASS:** нет. Guard/Q02 зелёные. Новые hashes только EnsureTaskPartitions + schema test.

## Правки reviewer

Только audit evidence + handoff (`progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`, этот файл, логи под `E17-repair-3-handoff-review/`). Продукт/тесты/guard/baseline **нет**. Коммита нет.

E17 остаётся **IN_PROGRESS**, итог **PARTIAL**. Следующее: Composer 2.5 review-only на том же HEAD+hashes → `evidence/E17-repair-3-handoff-composer-review.md` (этот файл не переписывать).
