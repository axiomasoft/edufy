# Фаза 4 — Чистые upstream-доработки локальных пакетов (`Tariffler`, `Billium`, `Commerz`, `SocKit`, `ControLLM` bridge)

**Цель фазы:**
1. Объединить расходящиеся compat-ветки `Tariffler` из `P0.4` (`chore/php86-pg19-compat-e2` от `c3e708361aa1d06379781479d4985f1f4de5bccc` → `TARIFFLER_E2_COMPAT_SHA` + `chore/php86-pg19-compat-e3` от живого `work/E4.2` `fe81c18720a7f2e4c3b6c3749b2927007911cae3` → `TARIFFLER_E3_COMPAT_SHA`, где `work/E3.3` `01d1d819`, `work/E3.4` `bddbbc8` и `SeatOccupancy.php` уже предки!), проверяя `git merge-base --is-ancestor` именно по **результирующим compat SHA**, вывести оставшуюся дельту из живого `git diff work/E2.1..work/E4.2`, зафиксировать единый глобальный D6 lock order (1:1 со `Spec 05` и `Spec 07`), исправить `packman.schema.auto_load_migrations = false` во всех 3 провайдерах и перевести `scripts/with-postgres.sh` на `postgres:19-alpine` (`P4.1`, `A3 #8`).
2. Реализовать **7** продукто-независимых расширений `Tariffler` (PR-1..PR-7: атрибуты, полный `decideMany`, spillover с backfill + `CHECK ((role = 'primary_included') = (rank = 1))` + `DEFERRABLE INITIALLY DEFERRED` триггер + immutable snapshot, иерархические сублимиты `S14`, `FundingCalendar` cadences, `PoolMode::Capacity` с `holderRef`/`version`/`used >= 0`, и **PR-7 `UsageStore` Split-Phase Host-TX Participation SPI для ВСЕХ 4 команд квот** — `ReserveUsage::prepareReserve()`/`executePreparedReserve(): ReservationReceipt`, `DispatchReservation::prepareDispatch()`/`executePreparedDispatch(): ReservationReceipt`, `SettleUsage::prepareSettle()`/`executePreparedSettle(): AllocationResult`, `SettleUsage::prepareRecord()`/`executePreparedRecord(): AllocationResult` и **`CorrectUsage::prepareCorrection()`/`executePreparedCorrection(): AllocationResult`** через `CommandJournal::runInTransaction()` с повторной проверкой `AuthorityHeads::check()` под блокировкой, `A5 #1`, `A5 #20`!) (`P4.2`).
3. Выполнить P0-блокер конфигурируемой PG-схемы `billium.schema` (PR-0: все 29 миграций + все `packages/core/src`, `packages/core/modules/*/src`, `packages/server/src`, **включая `LockSet.php:133,137` и `OnlineDdl.php:48,60,indexStatus()`**, широкий grep на 0 захардкоженных `public\.` / `'public'`, и живые тесты row locking + восстановления невалидного concurrent index в `commerce`), добавить ревизию `2027-01` (`credit`, scale-4) и закрывающие документы `act`/`upd` + `billium_document_delivery` (`BIGINT` FK) в `Billium` (`P4.3`).
4. Реализовать многопродавцовый checkout в `Commerz` через `<prefix>cart_placements` (**вставляется ПЕРВОЙ в транзакции**, `UNIQUE (cart_id, mode)` + составные отложенные прямые FK `FOREIGN KEY (order_id, cart_id) REFERENCES <prefix>orders (id, cart_id) DEFERRABLE INITIALLY DEFERRED` и `FOREIGN KEY (order_group_id, cart_id) REFERENCES <prefix>order_groups (id, cart_id) DEFERRABLE INITIALLY DEFERRED` — истинная PG-гарантия взаимной исключительности single vs group и запрет кросс-корзинной подмены, `A3 #15` + `B3 #33` + `A4 #12` + `A5 #19`!) → `<prefix>order_groups` (`UNIQUE (id, cart_id)`, `placement_mode GENERATED ALWAYS AS ('group') STORED` + immediate `FK (cart_id, placement_mode)`) → `<prefix>orders` (`UNIQUE (id, cart_id)`, `placement_mode GENERATED ALWAYS AS (CASE WHEN order_group_id IS NULL THEN 'single' ELSE 'group' END) STORED` + immediate `FK (cart_id, placement_mode)`, `seller_ref NOT NULL`, композитный FK `(order_group_id, cart_id)`) → `<prefix>order_group_allocations` (`FK (order_group_id, seller_ref, order_id)`) + `Checkout::placeGroup()` с сохранением 100% BC `Checkout::place(): OrderView`, строковой атрибуцией `QuotedLine::$adjustments`/`$taxLines` до про-рата и сверкой `$money->amountMinor` + валюты (`P4.4`).
5. Реализовать в `SocKit` пакетное чтение `Posts::readMany()` с каноническим скалярным ключом `"{$ref->panel->value}:{$ref->kind->value}:{$ref->id}"` и константными batch pre-admission + post-materialization re-check (`WHERE id = ANY(...)` × 2), публичный SPI ресурсной проверки `OutboxRelay`, P9 физическое стирание `Posts::erase` (`body = NULL` по `body_retained` CHECK!) и TDD-фикс не-`public` PG-схемы (`community`) (`P4.5`).
6. Собрать и квалифицировать мост `controllm/packages/tariffler` (`axiomasoft/controllm-tariffler`, requires **`axiomasoft/controllm`** [НЕ `controllm-core`!], consumers `["commerce"]`, пинуемый ТОЛЬКО в `P4.6`) с `AiCreditsMeterDefinition` (`version(): string`, true upper-bound `estimate()`, точный 11-ключевой allowlist 11/11 с `commerce_reservations_v2.json` `payload.upper_bounds` + `CommerceUpperBoundsMapper` ↔ `UpperBoundRequest` [`A5 #9`], scale из `$creditPolicy->creditScale`!), регистрацией через точный 5-аргументный Packman API **`$registrar->contributeSlot(MeterDefinition::class, 'controllm.ai_credits', AiCreditsMeterDefinition::class, priority: 0, key: 'ai.credits')`** (`A3 #14`, гейт `grep -rn -- '->contribute('` с явной проверкой `rc`, `A5 #26`) и явной точкой вызова `MeteredUsageCoordinator`/`ReserveUsage`/`SettleUsage`/`CorrectUsage` против **единого** слитого PHP 8.6 SHA `tariffler` из `P4.1`/`P4.2` (`P4.6`).

**Опорные материалы:**
- [specs/05-upstream-package-customizations.md](../../specs/05-upstream-package-customizations.md)
- [specs/03-controllm-standalone-package.md](../../specs/03-controllm-standalone-package.md)

**Железное правило фазы:** ни в одном из **5** upstream-репозиториев (`tariffler`, `billium`, `commerz`, `sockit`, `controllm`) не допускаются упоминания `edufy`, `school`, `ministry`, `44-ФЗ`, `402-ФЗ` или иные продуктовые костыли; каждый репозиторий проходит собственные `composer` гейты на PHP 8.6 + PostgreSQL 19 (без `--ignore-platform-reqs`!) и фиксируется чистым git-коммитом + точным 40-hex SHA.

---

## Состав и порядок подзадач фазы 4

| Подзадача | Файл | Репозиторий | Исполнитель (`codex`) | Effort | Независимый ревьюер | Зависимости |
|---|---|---|---|---|---|---|
| **P4.1** | [P4.1-tariffler-merge-and-core-e3-e4.md](P4.1-tariffler-merge-and-core-e3-e4.md) | `tariffler` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.4` |
| **P4.2** | [P4.2-tariffler-edufy-clean-extensions.md](P4.2-tariffler-edufy-clean-extensions.md) | `tariffler` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P4.1` |
| **P4.3** | [P4.3-billium-credit-unit-and-closing-docs.md](P4.3-billium-credit-unit-and-closing-docs.md) | `billium` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.4` |
| **P4.4** | [P4.4-commerz-multi-seller-split-coordinator.md](P4.4-commerz-multi-seller-split-coordinator.md) | `commerz` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.4` |
| **P4.5** | [P4.5-sockit-readmany-outbox-erasure-schema.md](P4.5-sockit-readmany-outbox-erasure-schema.md) | `sockit` | `gpt-6.2-astra` | `high` | **Gemini 4 Neon** (`high`) | `P0.4` |
| **P4.6** | [P4.6-controllm-tariffler-bridge-package.md](P4.6-controllm-tariffler-bridge-package.md) | `controllm` + `edufy` (pins) | `gpt-6.2-sol` | `high` | **GPT-6.2-Astra** (`high`) *(при эскалации → Neon)* | `P2.4`, `P4.1`, `P4.2` |

---

## Гейт выхода Фазы 4

В каждом из **5** upstream-репозиториев (`tariffler`, `billium`, `commerz`, `sockit`, `controllm`) подтверждены:
1. Чистое дерево (`git status --short` пуст) и записанный 40-hex SHA.
2. Фактический PHP `>= 8.6.0` (без `--ignore-platform-reqs` и без `config.platform.php = "8.4.0"`) и PostgreSQL 19 (`SHOW server_version_num` >= `190000`).
3. Штатные команды каждого пакета:
   - `tariffler`: `composer validate --strict && composer ci:lint && composer ci:test && composer ci:postgres && composer ci:consumer`
   - `billium`: `composer validate --strict && composer lint:check && composer analyse && composer config-schema && composer php-api && composer test && composer test:pg && composer gate` (+ `dart test` в `packages/contracts-dart`)
   - `commerz`: `composer validate --strict && composer lint:check && composer analyse && composer config-schema && composer api:check && composer test && composer test:pg && composer gate`
   - `sockit`: `composer validate --strict && composer check && composer test:pg`
   - `controllm`: чистый `composer install` на PHP 8.6 без `--ignore-platform-reqs`, `composer validate --strict`, Pint, PHPStan max, Pest (включая PG 19 smoke реального слота `QuotasPlugin`) + `php tools/bin/fetch-private --check` в `edufy`.
