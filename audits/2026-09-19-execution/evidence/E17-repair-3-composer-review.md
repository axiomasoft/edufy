# E17-repair-3 — Review (Composer 2.5, review-only)

## Идентичность review

- Reviewer этой сессии: **Composer 2.5** (назначение `stages.json` `review_model` для E17).
- Роль: **review-only**. Продукт, тесты, миграции, `TenantSqlGuard`, PHPStan baseline **не менялись**. Не stash/reset/commit.
- Snapshot: HEAD `8f2ac44c698fda429e30b03eabecdfc3164f9f31`; product producer `8af4a433d8dc184d9deaf2128570882c71b85e85` (`git merge-base --is-ancestor` → 0); ветка `feat/edufy-core`; dirty tree совпадает с handoff (P16.12 + E17-repair слои + audit evidence).
- Evidence исполнителя: [E17-repair-3.md](E17-repair-3.md). Grok review: [E17-repair-3-review.md](E17-repair-3-review.md) (**PASS**, не переписывался). Не трогались E00–E16, E17.md, E17-review.md, E17-repair-2-review.md.
- **Verdict утверждений E17-repair-3 (Q02 + Arch scope): PASS** — независимо подтверждены Pint/PHPStan, Arch, Feature-spot, Unit, guard/hashes, отсутствие `whereRaw`/`orWhereRaw`, SettingsPort, Notify, erasure.
- **Verdict этапа E17: IN_PROGRESS, не VERIFIED** (по запросу review и FINAL-VERIFICATION: полная финальная матрица / `final-report` / hosted CI не закрывают общий VERIFIED). Hosted CI **NOT_RUN** (`gh pr list --head feat/edufy-core` → `[]`).
- P9.2 / P13.3 не Done. REOPENED owners не снимались.

## Isolation preflight (reviewer)

| Проверка | Факт | Итог |
|---|---|---|
| `pwd` / HEAD | `/home/vostrikov/projects/edufy`; `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| Producer ancestor | `git merge-base --is-ancestor 8af4a43… HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` healthy; PHP **8.5.8** | PASS |
| `pg_isready` | accepting connections | PASS |
| Exclusive `edufy_test` | non-idle **0** до Arch, Feature-spot, Unit | PASS |
| Wrapper | `run-test-artisan.php tinker --execute`: `env=testing`, `db=edufy_test`, `disk=testing` | PASS |
| TenantSqlGuard vs HEAD | `git diff HEAD -- TenantSqlGuard.php` **0 байт**; sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` = working tree = HEAD blob | PASS (не ослаблен) |

Тесты: `docker compose exec -T -e PAO_DISABLE=1 app php scripts/test-artisan.php` **без** голого `--`.

## Утверждения исполнителя / Grok vs независимая проверка (Composer)

| Утверждение | Reviewer | Итог |
|---|---|---|
| Pint remaining **0**, EXIT 0 | RUNBOOK `--test --format=json`: EXIT **0**, `files: []` | **CONFIRMED** (Q02) |
| PHPStan `[OK] No errors` | `clear-result-cache` → analyse max scope; EXIT **0**; `phpstan.neon` без `baseline` / `ignoreErrors` | **CONFIRMED** (Q02) |
| Arch **70 passed** (1293), EXIT 0 | EXIT **0**, **70 passed (1293)**, 33.44s, seed **1789970260** | **CONFIRMED** counts |
| Feature-spot **47 passed** (246), EXIT 0 | Тот же набор файлов: EXIT **0**, **47 passed (246)**, 51.91s, seed **1789970308** | **CONFIRMED** |
| Unit **27 passed** (182), EXIT 0 | EXIT **0**, **27 passed (182)**, 0.34s, seed **1789970381** | **CONFIRMED** |
| Guard sha256 `c50925a3…` | `sha256sum` + `git show HEAD:…` совпали; diff 0 | **CONFIRMED** |
| `Modules` без `whereRaw`/`orWhereRaw` | `rg` — пусто | **CONFIRMED** |
| SettingsPort, не raw `set_definitions`/`set_values` в Clubs detectors | `SettingsPort` в detectors; grep `set_definitions`/`set_values` в `Modules/Clubs/.../Detectors` — пусто | **CONFIRMED** |
| Notify `whereJsonContains`; erasure paged `get()`, не `cursor()` | `Notify.php:207` `whereJsonContains`; grep `->cursor(` в erasure/Notify/DigestJob — пусто | **CONFIRMED** |
| 8 файлов sha256 + diff **270 / 120** | Все 8 sha256 совпали с [E17-repair-3.md](E17-repair-3.md); `git diff --stat` **8 files changed, 270 insertions(+), 120 deletions(-)** | **CONFIRMED** |
| Feature full / F-matrix / Deptrac / plan-lint held | Не перегонялись; held counts как в Grok review | **HELD** |
| Hosted CI | `gh pr list --head feat/edufy-core` → `[]` | **NOT_RUN** |

Независимые логи: [E17-repair-3-composer-review/](E17-repair-3-composer-review/) (`pint.json`, `phpstan.txt`, `suite-arch.txt`, `suite-feature-spot.txt`, `suite-unit.txt`).

## Target checks (reviewer)

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **0** | remaining **0** | **PASS** (Q02) |
| PHPStan max | `clear-result-cache` + `phpstan analyse --no-progress --memory-limit=1G` | **0** | `[OK] No errors` | **PASS** (Q02) |
| Arch | `php scripts/test-artisan.php --compact --no-tia --testsuite=Arch` | **0** | **70 passed** (1293), seed **1789970260** | **PASS** |
| Feature spot | ClubVettingDrivers, AiCoreSchema, DurableDelivery, DigestWindow, Erasure, ClubDetectors, TimetableWriter | **0** | **47 passed** (246), seed **1789970308** | **PASS** |
| Unit | `php scripts/test-artisan.php --compact --no-tia --testsuite=Unit` | **0** | **27 passed** (182), seed **1789970381** | **PASS** |
| Feature full | — | — | held counts seed **1789933750** (repair-2) | **HELD** |
| F-matrix / Deptrac / plan-lint | — | — | held repair-2 | **HELD** |
| Hosted CI | нет PR на `feat/edufy-core` | — | — | **NOT_RUN** |

Feature-spot paths (совпадают с Grok):

- `tests/Feature/Moderation/ClubVettingDriversTest.php`
- `tests/Feature/AiCore/Schema/AiCoreSchemaTest.php`
- `tests/Feature/Notifications/DurableDeliveryTest.php`
- `tests/Feature/Notifications/Digest/DigestWindowTest.php`
- `tests/Feature/Platform/Erasure/ErasureTest.php`
- `tests/Feature/Clubs/Invariants/ClubDetectorsTest.php`
- `tests/Feature/Timetable/TimetableWriterTest.php`

## Spot-check кода (read-only)

1. **TenantSqlGuard** — без diff vs HEAD; OR/union/with guard на школьном SQL (стр. ~295) на месте; allowlist Arch не расширялся в repair-3 scope.
2. **Arch `TenantBypassTest`** — 70/70 закрывает прежний FAIL из repair-2-review (12× `whereRaw`/`orWhereRaw` в Modules).
3. **Clubs detectors** — конъюнктивные `where`/`whereColumn`/`whereNull`; настройки через `SettingsPort` + tenant runners.
4. **Notify** — `whereJsonContains(column: 'data', value: ['event_id' => …])` (bound JSON, не сырой `whereRaw`).
5. **Erasure / Digest** — keyset + paged `get()`; без `cursor()` (иначе Guard «Raw-доступ…»).

## Findings

| Severity | Finding |
|---|---|
| — | **Blocker repair-2** (Pint remaining, PHPStan 3, Arch whereRaw) **закрыты** на этом snapshot. |
| Minor | Полный Feature process-green по-прежнему **не** доказан (repair-2-review: risky `SourceContractsTest` + `failOnRisky`). Repair-3 не перегонял full suite; held **counts** только. |
| Nit | Random seeds отличаются от исполнителя/Grok — ожидаемо; counts/assertions совпали. |

Нет Major/Blocker в **продукте** repair-3.

## Согласование с Grok review

Grok [E17-repair-3-review.md](E17-repair-3-review.md): **PASS** на том же HEAD+hashes. Composer независимо воспроизвёл те же **counts** и EXIT **0** на Q02, Arch, Feature-spot, Unit; guard и 8/8 sha256 совпали. Расхождений по фактам нет.

## Правки reviewer

Только этот файл и логи в `E17-repair-3-composer-review/`. Продукт / `progress.md` / `CONTINUATION.md` / чужие evidence **не** менялись. Коммита нет.

## Итог

| Объект | Verdict |
|---|---|
| **E17-repair-3** (утверждения исполнителя) | **PASS** |
| **E17** (финальная приёмка) | **IN_PROGRESS**, **не VERIFIED** |
| **Hosted CI** | **NOT_RUN** (нет PR) |
| **Второй независимый review repair-3** | **PASS** (Grok + Composer) |

Следующее по FINAL-VERIFICATION: при необходимости обновить handoff/progress владельцем; `evidence/final-report.md` и полная матрица F/S/Q — отдельно от repair-3 gate.
