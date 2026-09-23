# E17-repair-3 — Review (Grok 4.6 · high, review-only)

## Идентичность review

- Reviewer этой сессии: **Grok 4.6 · high** (E17 executor-role; эта сессия **review-only** по FINAL-VERIFICATION). Назначение `stages.json` `review_model` для E17 — Composer 2.5; тот шаг **ещё не** выполнен.
- Роль: **review-only**. Продукт, тесты, миграции, TenantSqlGuard, PHPStan baseline **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → 0); ветка `feat/edufy-core`; `git status --short` = **129** строк (P16.12 + E17-repair + E17-repair-2 + E17-repair-3 + этот review).
- Evidence исполнителя: [E17-repair-3.md](E17-repair-3.md) + логи [E17-repair-3/](E17-repair-3/). Не переписывались [E17.md](E17.md) / [E17-review.md](E17-review.md) / [E17-repair-2-review.md](E17-repair-2-review.md).
- **Verdict review утверждений исполнителя: PASS** (Q02 Pint/PHPStan, Arch, Feature-spot EXIT 0, Unit, guard/hashes, whereRaw, SettingsPort, Notify, erasure — независимо подтверждены).
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED.** Нужен Composer 2.5 PASS на **том же** HEAD+hashes. Hosted CI **NOT_RUN** (нет PR).
- P9.2 / P13.3 не Done. REOPENED owners **не** снимались.
- Среда: Serena MCP резолвил пути в `swissknifeman`, не `edufy` (`FileNotFoundError`). Код читался напрямую. Это дефект среды, не skip проверки.

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `pwd` / HEAD | `/home/vostrikov/projects/edufy`; `git rev-parse HEAD` = `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer | `git merge-base --is-ancestor 8af4a433d8dc184d9deaf2128570882c71b85e85 HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` **healthy**; PHP **8.5.8** | PASS |
| `pg_isready` | accepting connections | PASS |
| Exclusive `edufy_test` | non-idle **0** до Arch, Feature-spot и Unit | PASS |
| Wrapper | `run-test-artisan.php tinker --execute`: `env=testing`, `db=edufy_test`, `disk=testing`, `root=/var/www/html/storage/framework/testing`, cache/session/queue = array/array/sync | PASS |
| `migrate:status` | хвост миграций **Ran** (не cold Pending) | INFO |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` = **0 байт**. sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` = HEAD blob | PASS (не ослаблен) |

PHP в app-контейнере. Тесты: `docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php` **без** голого `--`.

## Утверждения исполнителя vs независимая проверка

| Утверждение | Источник | Reviewer | Итог |
|---|---|---|---|
| Pint remaining **0**, EXIT 0 | [E17-repair-3/pint.json](E17-repair-3/pint.json) `files: []` | Independent RUNBOOK `--test --format=json`: EXIT **0**, `files: []` | **CONFIRMED** (Q02) |
| PHPStan `[OK] No errors`, EXIT 0 | [E17-repair-3/phpstan.txt](E17-repair-3/phpstan.txt) | `phpstan.neon` **без** baseline include / `ignoreErrors`. Сначала 0.89s (result cache). `clear-result-cache` → `/tmp/phpstan`. Повтор: EXIT **0**, `[OK] No errors`, 3.39s. `--no-cache` в этой версии **нет** | **CONFIRMED** (Q02) |
| Arch 70 passed (1293), seed **1789965553**, EXIT 0 | [E17-repair-3/suite-arch.txt](E17-repair-3/suite-arch.txt) | Independent: EXIT **0**, **70 passed (1293)**, 34.97s, seed **1789969327** | **CONFIRMED** counts; новый seed |
| Feature-spot 47 passed (246), seed **1789965694**, EXIT 0 | [E17-repair-3/suite-feature-spot.txt](E17-repair-3/suite-feature-spot.txt) | Independent тот же набор файлов: EXIT **0**, **47 passed (246)**, 52.44s, seed **1789969384**. `failOnRisky=true` → process-green | **CONFIRMED** |
| Unit 27 passed (182), seed **1789965764**, EXIT 0 | [E17-repair-3/suite-unit.txt](E17-repair-3/suite-unit.txt) | Independent: EXIT **0**, **27 passed (182)**, 0.34s, seed **1789969496** | **CONFIRMED** |
| Guard sha256 `c50925a3…` unchanged | E17-repair-3.md | `sha256sum` + `git show HEAD:… \| sha256sum` совпали; diff 0 | **CONFIRMED** |
| `rg whereRaw\|orWhereRaw Modules` пусто | E17-repair-3.md | Independent grep: **No matches** | **CONFIRMED** |
| SettingsPort, не `set_definitions`/`set_values` table | E17-repair-3.md | Clubs detectors: `SettingsPort` + `runForSchool`/`runPlatform`; grep `set_definitions`/`set_values` в detectors — пусто | **CONFIRMED** |
| Notify `whereJsonContains`; erasure paged `get()` не `cursor()` | E17-repair-3.md | `Notify.php:207` named `whereJsonContains`. PostgresGrammar: `($column)::jsonb @> $value` + `parameter()`. Grep `->cursor(` в Files/Notifications erasure+Notify+DigestJob — пусто; paged `get()` | **CONFIRMED** |
| 8 файлов sha256 + diff 270/120 | E17-repair-3.md | Все 8 sha256 совпали; `git diff --stat` **270 insertions / 120 deletions** | **CONFIRMED** |
| Feature full / F-matrix / Deptrac / plan-lint held | E17-repair-3.md | Не перегонялись: HEAD+hashes совпали. Held **counts** 1789933750 / 1789935290. Process-green полного Feature **не** held: [E17-repair-2-review.md](E17-repair-2-review.md) отверг EXIT 0 из-за `failOnRisky` + SourceContractsTest | **HELD counts**; EXIT 0 полного Feature **не** confirmed |

Независимые логи: [E17-repair-3-review/](E17-repair-3-review/).

## Target checks (reviewer)

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK `--test --format=json` | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **0** | remaining **0** (`files: []`) | **PASS** (Q02) |
| PHPStan max (после `clear-result-cache`) | `docker compose exec -T -e PAO_DISABLE=1 app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **0** | `[OK] No errors` | **PASS** (Q02) |
| Arch `--testsuite=Arch` | `php scripts/test-artisan.php --compact --no-tia --testsuite=Arch` | **0** | **70 passed** (1293), 34.97s, seed **1789969327** | **PASS** |
| Feature spot | ClubVettingDrivers + AiCoreSchema + DurableDelivery + DigestWindow + Erasure + ClubDetectors + TimetableWriter | **0** | **47 passed** (246), 52.44s, seed **1789969384** | **PASS** |
| Unit `--testsuite=Unit` | `php scripts/test-artisan.php --compact --no-tia --testsuite=Unit` | **0** | **27 passed** (182), 0.34s, seed **1789969496** | **PASS** |
| Feature full | — | — | held seed 1789933750 counts | held counts; EXIT 0 **не** held |
| F-matrix / Deptrac / plan-lint | — | — | held E17-repair-2 | held |
| Hosted CI | `gh pr list --head feat/edufy-core --json number,url,title` → `[]`, EXIT 0 | — | нет PR | **NOT_RUN** |
| F11 concurrency | — | — | — | **NOT_RUN** |

## Корни (1–6)

### 1. TenantSqlGuard — не ослаблен

Строка 295 всё ещё `\b(or|union|with)\b|--|/*/'` (плюс named nullable-school OR на фиксированном списке таблиц — **HEAD**, не blanket allowlist). Diff vs HEAD: пусто. sha256 совпал с repair-2-review и с HEAD blob.

Allowlist Arch `TenantBypassTest` **не** расширялся: только `BelongsToSchoolScope::getQuery` и `NamedStateMachine::toBase`. `set_values` table — только `CachedSettingsRepository`.

### 2. Arch TenantBypassTest / whereRaw

Independent Arch 70 passed закрывает Blocker repair-2 (`TenantBypassTest` 12 `whereRaw`/`orWhereRaw`). `rg whereRaw|orWhereRaw Modules` пусто. Clubs detectors больше не в violation list.

### 3. `whereJsonContains` — bound `?` / `::jsonb`

`Notify::materializeParent`: `whereJsonContains(column: 'data', value: ['event_id' => $eventId])`. Laravel `Grammar::whereJsonContains` → `parameter($where['value'])`; `PostgresGrammar::compileJsonContains` → `'('.$column.')::jsonb @> '.$value`. Нет quotes в SQL; `@>` не триггерит `or|union|with`. Feature-spot DurableDelivery EXIT 0 — runtime не упёрся в Guard.

### 4. Clubs detectors — conjunctive SQL + SettingsPort

- `MinorWithoutParentApprovalDetector`: два прохода `whereNull('student.birth_date')` / `where('student.birth_date', '>', $cutoff)` вместо OR; settings через `SettingsPort::resolve` в `runPlatform` / `runForSchool`.
- `OverlappingScheduleDetector`: четыре конъюнктивных `JoinClause` (`whereColumn` / `whereNull` / `whereNotNull`), без `orWhere`.
- `SessionOnExcludedDayDetector`: `whereIn(day_type)` + `whereNull(grade/class_id)`; calendar setting через SettingsPort в `runForSchool`.

Нет `DB::table('set_definitions'|'set_values')` — ownership.foreign не обходится сырой таблицей.

### 5. Erasure — не `cursor()`

`NotificationErasureHandler` / `DigestJob`: keyset + paged `get()` (limit 100/200). PHP-фильтр `mentionsSubject` вместо `data <> ?::jsonb` / ILIKE. `getRawOriginal('created_at')` конкатенируется только после `is_string`. `FileErasureHandler`: `ModelSnapshot::stringList` вокруг `pluck()->all()` (PHPStan `array_unique`). Grep `->cursor(` по этим файлам пуст. Feature Erasure в spot EXIT 0.

### 6. Q02 не held

Pint и PHPStan **перегнаны** в этой сессии, не взяты из логов исполнителя. PHPStan recapture после `clear-result-cache`. `phpstan.neon` level max, paths `app`+`Modules`, include только Larastan — **нет** baseline.

## Findings

| Severity | Finding |
|---|---|
| **Blocker** (этап E17, не продукт repair-3) | E17 acceptance: Composer 2.5 review **NOT_RUN**; hosted CI **NOT_RUN**. VERIFIED запрещён до обоих review PASS; CI честно NOT_RUN без PR. |
| Minor | Полный Feature process-green по-прежнему не доказан (repair-2: 1 risky SourceContractsTest + `failOnRisky`). Repair-3 этого не маскирует: full suite held как **counts**. |
| Nit | Pint JSON `time.total=0` при wall ~0.5s — формат PHP CS Fixer, не remaining. PHPStan CLI не имеет `--no-cache`; recapture через `clear-result-cache`. |
| Nit | Serena MCP в этой сессии смотрел `swissknifeman`, не `edufy`. На verdict не влияет. |

Нет Major/Blocker в **продукте** repair-3. Blocker repair-2 (Pint remaining, PHPStan 3, Arch whereRaw) **закрыты**.

## Что confirmed / held / регрессия

**Confirmed:** Q02 Pint remaining 0; PHPStan `[OK]` без baseline; Arch 70 passed (independent seed 1789969327); Feature-spot 47 passed EXIT 0 (seed 1789969384); Unit 27 passed (seed 1789969496); TenantSqlGuard не ослаблен; Modules без whereRaw/orWhereRaw; SettingsPort; Notify `whereJsonContains`; erasure paged `get()`; hashes 8/8; diff 270/120.

**Held:** полный Feature (counts 1789933750; EXIT 0 не held); F-matrix counts 1789935290; Deptrac 0/0/5739; plan-lint 0 ERROR / 2 WARN; F11.

**Регрессия vs E17-repair-2 review:** нет. Q02 и Arch стали зелёными относительно Composer FAIL.

## Правки reviewer

Только audit evidence + handoff (`progress.md`, `CONTINUATION.md`, `NEXT-SESSION.md`, этот файл, логи под `E17-repair-3-review/`). Продукт/тесты/guard/baseline **нет**. Коммита нет.

E17 остаётся **IN_PROGRESS**. Следующее: Composer 2.5 review-only на том же snapshot → `evidence/E17-repair-3-composer-review.md` (этот файл не переписывать).
