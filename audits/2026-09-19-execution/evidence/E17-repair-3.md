# E17-repair-3 — Q02 + Arch after E17-repair-2 review FAIL

## Идентичность

- Исполнитель: Cursor Agent **Grok 4.6** high
- HEAD: `8f2ac44c698fda429e30b03eabecdfc3164f9f31` (не менялся)
- Product producer: `8af4a433d8dc184d9deaf2128570882c71b85e85` (ancestor of HEAD)
- Dirty: P16.12 сохранён; E17-repair + E17-repair-2 + этот слой. Не stash/reset/commit.
- E17 **не VERIFIED**. Hosted CI **NOT_RUN** (`gh pr list` timeout, PR нет). P9.2 / P13.3 не Done.
- TenantSqlGuard **не** менялся. Diff vs HEAD = 0 строк. sha256 `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3`. PHPStan baseline **нет**.
- Review [E17-repair-2-review.md](E17-repair-2-review.md) **не переписывался**. E00–E16, E17.md, E17-review.md не трогались.

## Вход (review FAIL)

Composer 2.5 review-only [E17-repair-2-review.md](E17-repair-2-review.md): Q02 Pint remaining `TimetableWriterTest.php`; PHPStan 3 (`FileErasureHandler` `array_unique`, `DigestJob` / `NotificationErasureHandler` `mixed . '|'`); independent Arch 1 failed (`TenantBypassTest` 12 `whereRaw`/`orWhereRaw`). Feature/F-matrix **counts** 0 failed held.

## Решение

1. Pint: indent тела `runForSchool` closure в `TimetableWriterTest` вокруг `setTestNow` try/finally.
2. PHPStan: `ModelSnapshot::stringList` вокруг `pluck()->all()`; `getRawOriginal('created_at')` только после `is_string`.
3. Arch: убрать `whereRaw`/`orWhereRaw` из Modules src. Guard и `TenantBypassTest` allowlist **не** расширялись.
   - Clubs detectors: конъюнктивные `where` / `whereColumn` / `whereNull`; settings через `SettingsPort` + `runForSchool`/`runPlatform` (не `DB::table('set_definitions'|'set_values')` — ownership.foreign).
   - `Notify`: `whereJsonContains('data', ['event_id' => …])` → SQL `("data")::jsonb @> ?`, без quotes и без `whereRaw`.
   - Erasure: без `data <> ?::jsonb` / `ILIKE`; PHP-фильтр упоминаний + keyset, который всегда двигается. `cursor()` нельзя: SQL уходит без Eloquent в backtrace → TenantSqlGuard `Raw-доступ… запрещён`. Остаётся paged `get()`.

## Diff scope (product)

| Файл | sha256 |
|---|---|
| `Modules/Clubs/src/Domain/Detectors/MinorWithoutParentApprovalDetector.php` | `4709cba1a9013c7b4a1d12d57282937e7cc416bfb4fa9ad29237d6902cdde4c5` |
| `Modules/Clubs/src/Domain/Detectors/OverlappingScheduleDetector.php` | `137fd816189c7350d459128a62a39a6d0f146b9763357e5a248b032d770aef18` |
| `Modules/Clubs/src/Domain/Detectors/SessionOnExcludedDayDetector.php` | `a4ee4dbaf5f712e9ccaa9a7e0052a24a9390d56756d439276e7bb7cfda68c79b` |
| `Modules/Files/src/Infrastructure/Erasure/FileErasureHandler.php` | `d83d8c10846c64cc7e798f53c62df61e1af25e323fb74e0d547b45382ac28fab` |
| `Modules/Notifications/src/Application/Digest/DigestJob.php` | `66801875b00baf1b2c3a4b671b35431ba8f347c7833b8b962ac0a8ec66026372` |
| `Modules/Notifications/src/Application/Notify.php` | `3e4256d4f1a01239a51a0e0cb79ee567d409039ab957879131b6f7f665504162` |
| `Modules/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php` | `0e05c780983e10d35310583d56b7184a44c6cc6174233ec8a6e0fa25d4c02a3a` |
| `tests/Feature/Timetable/TimetableWriterTest.php` | `f21d59b32905a391b4b98db3393c2aa54764b0a5a3b6ce7a80a18a852850a6c4` |
| `Modules/Platform/src/Infrastructure/Tenancy/TenantSqlGuard.php` | `c50925a37c03a8b7d2daec3f1858bb5a6bda9a8b9695412f4d9bdf6dadf7cbc3` (unchanged) |

`git diff --stat` этих 8 файлов: 270 insertions / 120 deletions. Чужой P16.12 не правился, кроме Clubs detectors (HEAD/producer), которые краснили Arch.

`rg whereRaw|orWhereRaw Modules` — пусто.

## Isolation

| Проверка | Факт | Итог |
|---|---|---|
| HEAD | `8f2ac44c698fda429e30b03eabecdfc3164f9f31` | PASS |
| producer ancestor | `git merge-base --is-ancestor 8af4a43… HEAD` → 0 | PASS |
| Docker | `edufy_app` / `edufy_pgsql` / `edufy_redis` healthy; PHP 8.5.8 | PASS |
| `pg_isready` | accepting | PASS |
| exclusive `edufy_test` | non-idle **0** до Arch, Feature-spot, Unit | PASS |
| wrapper | `run-test-artisan.php tinker --execute`: `APP_ENV=testing` `DB=edufy_test` | PASS |
| TenantSqlGuard | diff 0; sha256 совпал с repair-2-review | PASS |

PHP в app-контейнере. Тесты: `docker compose exec -T app php scripts/test-artisan.php` **без** голого `--`.

## Target checks

| Проверка | Команда | Exit | Counts/seed | Итог |
|---|---|---:|---|---|
| Pint RUNBOOK `--test --format=json` | `docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php` | **0** | remaining **0** (`files: []`) | **PASS** (Q02) |
| PHPStan max | `docker compose exec -T -e PAO_DISABLE=1 app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` | **0** | `[OK] No errors` | **PASS** (Q02) |
| Arch `--testsuite=Arch` | `php scripts/test-artisan.php --compact --no-tia --testsuite=Arch` | **0** | **70 passed** (1293), 23.94s, seed **1789965553** | **PASS** |
| Feature spot | ClubVettingDrivers + AiCoreSchema + DurableDelivery + DigestWindow + Erasure + ClubDetectors + TimetableWriter | **0** | **47 passed** (246), 50.41s, seed **1789965694**; **0 failed** | **PASS** |
| Unit `--testsuite=Unit` | recapture | **0** | **27 passed** (182), 0.32s, seed **1789965764** | **PASS** |
| Feature full | — | — | held E17-repair-2 seed **1789933750** (0 failed / 1 risky) | held counts |
| F-matrix | — | — | held seed **1789935290** | held |
| Deptrac | — | — | held E17-repair-2 0/0/5739 | held |
| plan-lint | — | — | held 0 ERROR / 2 WARN | held (Q03) |
| Hosted CI | `gh pr list --head feat/edufy-core` | timeout | нет PR | **NOT_RUN** |

Логи: [E17-repair-3/](E17-repair-3/).

Feature-spot после первой попытки: `cursor()` на intents → 11 failed (TenantSqlGuard). Заменён paged `get()`; rerun EXIT 0.

Полный Feature не гонялся: seed 1789933750 ещё валиден на том же HEAD; точечные файлы зелёные.

## E17 acceptance

E17 остаётся **IN_PROGRESS**. Локально Q02 Pint/PHPStan зелёные и Arch 0 failed на этом dirty snapshot. Закрытие требует Grok review-only PASS + Composer 2.5 review PASS на **том же** HEAD+hashes. Hosted CI честно **NOT_RUN**. REOPENED owners не снимать. P9.2 / P13.3 не Done.

## Следующая сессия

Модель и промпт: [NEXT-SESSION.md](../NEXT-SESSION.md). Review-only Grok 4.6 high, затем Composer 2.5, тот же snapshot.
