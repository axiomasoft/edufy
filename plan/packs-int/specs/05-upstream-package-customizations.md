# Спецификация 05 — Чистые upstream-доработки локальных пакетов (Фазы 0, 3, 4 — без костылей)

Все доработки локальных пакетов выполняются **строго как чистые, продукто-независимые, обратно-совместимые расширения** в репозиториях `/home/vostrikov/projects/packages/<pkg>`, проходят собственный CI каждого пакета (PHP 8.6, PG 19, PHPStan max, Pest/PHPUnit, Pint) и фиксируются точными 40-символьными SHA в `edufy/architecture/manifests/private-packages.json`.

**Абсолютный запрет:** в upstream-пакетах (`vaulter*`, `tariffler`, `billium`, `commerz`, `sockit`, `chatom`, `tenant`) **запрещено** упоминать `edufy`, `school`, `ministry`, `rub`, `44-ФЗ`, `OwnerAdmission` или добавлять host-специфичные CLI-флаги вроде `--admission-guard`. Вся бизнес-специфика Edufy живёт исключительно в адаптерах и owner-обёртках внутри `edufy/modules/*`.

---

## 1. Семейство `vaulter*` (все 5 репозиториев) — Задачи `P0.4`, `P3.1`, Спецификации 04 и 11

### 1.1 `vaulter` (`20db86fb9ddd7aa5c764ac9e6d83339406020fdf`)
1. **PHP 8.6 (`P0.4`):** обновить ограничение `"php": ">=8.4 <8.7"` во всех 9 `composer.json` (`root`, `core`, `media`, `drive`, `documents`, `vaulter`, `webhooks`, `azguard`, `filament`). `ModuleApplier::schema()` (`packages/core/src/Modules/ModuleApplier.php:149`) уже соблюдает `packman.schema.auto_load_migrations = false`.
2. **Единый транзакционный `NodeDeletionGuard` SPI (`P3.1`, Audit A2 #8):**
   - Добавить в `axiomasoft/vaulter-drive` единый namespace `Security`:
     - **Интерфейс:** `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` (`#[Spi(kind: SpiKind::Implement, since: '1.0')]`) с единственным методом:
       `public function assertDeletable(NodeDeletionCheck $check): void;`
     - **DTO:** `Vaulter\Drive\Data\Security\NodeDeletionCheck`:
       `public function __construct(string $operation, ?string $tenantId, string $driveId, ?string $nodeId, array $ancestorNodeIds, ?string $fileId, ?string $revisionId, string $actorRef)`
       - `$operation`: строго одно из `'trash_node'`, `'purge_node'`, `'delete_drive'`, `'purge_drive_finish'`, `'delete_file_revision'`.
       - `$ancestorNodeIds` (`list<string>`): собирается самими Drive-экшенами **внутри той же заблокированной транзакции** (цепочка всех папок-предков от корня Drive до родителя `$nodeId`), чтобы `subtree`-hold на предке гарантированно блокировал удаление любого потомка!
     - **Исключение:** `Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException` (HTTP `423 Locked`, код `vaulter.drive.deletion_blocked_by_hold`, поля `$reason` и `?DateTimeImmutable $holdUntil`).
     - **Дефолт в upstream:** `Vaulter\Drive\Security\AllowNodeDeletionGuard` (no-op `assertDeletable()`, 100% BC).
   - Вызывать `$this->deletionGuard->assertDeletable($check)` внутри `VaulterDatabase::transaction()` **строго ПОСЛЕ захвата штатных блокировок** во всех **5** точках удаления:
     1. `packages/drive/src/Actions/Trash/TrashNodeAction.php` (`'trash_node'`)
     2. `packages/drive/src/Actions/Trash/PurgeNodeAction.php` (`'purge_node'`; автоматически защищает и `packages/drive/src/Console/PurgeTrashCommand.php`, который перехватывает `NodeDeletionBlockedException` и продолжает обработку остальных узлов!)
     3. `packages/drive/src/Actions/Drives/DeleteDriveAction.php` (`'delete_drive'`)
     4. `packages/drive/src/Actions/Drives/PurgeDriveStepAction.php::finish()` (`'purge_drive_finish'` — блокирует финальный purge диска, если на диске или потомке появился активный hold!)
     5. `packages/drive/src/Actions/Files/DeleteFileRevisionAction.php` (`'delete_file_revision'`)

### 1.2 `vaulter-collaboration` (`7ceaa0ff6729d3ab4ba2f3deba7ae4d99a04f711`)
1. **PHP 8.6 (`P0.4`):** `"php": ">=8.4 <8.7"` в обоих `composer.json`.
2. **Критичный PR: снятие хардкода `tenant_id bigint` / `(int)` casts (все 8 точных файлов, Audit A2 #41!):**
   1. `packages/collaboration/src/Schema/StrictRoomSchema.php:86,102` — заменить `$table->bigInteger('tenant_id')` на `HostKeyColumns::add($table, 'tenant_id', nullable: false, index: false)` в `clientIds()` (`v_collaboration_client_ids`) и `commands()` (`v_collaboration_commands`).
   2. **`packages/collaboration/src/Schema/CollaborationSchema.php:42-51`** — добавить `KeyColumnExpectation(..., 'tenant_id', 'HK')` для `v_collaboration_client_ids` и `v_collaboration_commands` в `keyColumns()`.
   3. `packages/collaboration/src/CollaborationHub.php:233,250` — убрать `(int) $call->tenant` в `bindBrowser()` и `appendFenced()`.
   4. `packages/collaboration/src/Persistence/CommandJournal.php:100,445` — убрать `(int) $scope->tenant` в `register()` и `scope()`.
   5. `packages/collaboration/src/RoomOwnership.php:55,158,163,178,189,214` — исправить `selectProfile()` (L55 больше НЕ понижает UUID/string тенанта со `'strict'` до `'standard'`!), перевести `int $tenant` и `LogTables::int($row->tenant_id)` на `int|string` host-key.
   6. `packages/collaboration/src/Persistence/CommandActor.php:29` — разрешить валидные строковые/UUID host-keys вместо жёсткого `(string)(int)$tenant !== $tenant`.
   7. `packages/collaboration/src/Http/Controllers/Collaboration/HubCommandController.php:79` — убрать `(int) $doc->tenantId` в `acquire()` (при `null` — явный отказ вместо `0`).
   8. `docs/database/sql/collaboration-agent.sql:19,33` — обновить документационный SQL.
   - Тест-гейт: полный strict-room + command journal цикл под `VAULTER_HOST_KEYS=uuid` и `bigint` на PG 19.

### 1.3 `vaulter-editor-pro` (`070d9f6c46803e92bcca0467c53a57821df782ac`)
1. **PHP 8.6 (`P0.4`):** `"php": ">=8.4 <8.7"` во всех 3 `composer.json`.
2. **Удаление костыля для `CommandActor`:** после фикса `vaulter-collaboration` удалить обнуление нецелочисленного `$rawTenant` в `packages/exchange/src/Operations/ExchangeOperations.php:966-968` (передавать канонический `$rawTenant` напрямую!) и синхронизировать `docs/database/sql/*.sql`.

### 1.4 `vaulter-sheets` (`5cf7cf4fc0a50d8631270803ba6e9812b10bb0cc`)
1. **PHP 8.6 (`P0.4`):** `"php": ">=8.4 <8.7"` в обоих `composer.json`.
2. **Критичный PR: `HostKeyColumns::sqlType()`, снятие `?? 0` у writer'ов И снятие `'0'`/`0` sentinels у queued reader'ов (8 точек правки: 6 PHP-файлов + 3 SQL-шаблона, Audit A2 #41!):**
   - **Схема и 3 SQL-шаблона:**
     1. `packages/sheets/src/Schema/SheetsSchema.php:27-72` — переписывать `tenant_id` и `subject_id` через `Vaulter\Schema\HostKeyColumns::sqlType($db->getDriverName())` в `SheetsSchema::create()` и объявить `'HK'` в `SheetsSchema::keyColumns()` для `v_sheets_commands`, `v_sheets_exchange_admissions`, `v_sheets_exchange_jobs`.
     2. `packages/sheets/database/sql/{sheets_commands,sheets_exchange_admissions,sheets_exchange_jobs}.sql` — синхронизировать типы `tenant_id` и `subject_id`.
   - **3 writer-точки (убрать небезопасный `?? 0`, падающий на PG `uuid`):**
     3. `packages/sheets/src/Actions/CommitWorkbookCommand.php:331,334`
     4. `packages/sheets/src/Realtime/AppendWorkbookMutation.php:258,260`
     5. `packages/sheets/src/Exchange/ExchangeActorScope.php:25,28`
     — при `tenancy.enabled === true` и отсутствующем `tenant->id` / `actor->id` бросать fail-closed исключение вместо подстановки `0`.
   - **2 queued reader-точки (убрать `'0'` / `0` sentinels при восстановлении фонового задания!):**
     6. **`packages/sheets/src/Jobs/RunWorkbookCommand.php:60-63`** — убрать `$ctxTenant = $context->operation->tenant->id ?? '0'` и `(string) ($actor->id ?? 0) !== $subjectId`; при отсутствующем tenant или actor в контексте возвращать fail-closed отказ (не сравнивать с `'0'`/`0`!).
     7. **`packages/sheets/src/Jobs/RunWorkbookExchange.php:78-81`** — убрать `($context->operation->tenant->id ?? '0') !== $tenantId` и `(string) ($actor->id ?? 0) !== $subjectId`; требовать непустой валидный tenant и actor.
   - Тест-гейт: commit workbook command + exchange admission/job + realtime mutation + queued job recovery (вкл. негативный тест на старую запись с отсутствующим контекстом!) под `VAULTER_HOST_KEYS=uuid` на PG 19.

### 1.5 `vaulter-ai` (`b1d90d2799b8e75ca94776724f5c20d3a07a98fe`)
1. **PHP 8.6 (`P0.4`):** `"php": ">=8.4 <8.7"` во всех 7 `composer.json`.
2. **Критичный PR (`packman.schema.auto_load_migrations` — S21):**
   - В `packages/core/src/OfficeServiceProvider.php:138` и `packages/documents/src/DocumentsAiServiceProvider.php:91` обернуть `$this->loadMigrationsFrom(...)` проверкой:
     ```php
     if ($this->app->make(ConfigRepository::class)->get('packman.schema.auto_load_migrations', true) === true) {
         $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
     }
     ```
   - Синхронизировать документационный `docs/database/sql/ai-documents.sql:7,42,55`.
   - Тест-гейт: загрузка `OfficeServiceProvider` + `DocumentsAiServiceProvider` с `packman.schema.auto_load_migrations = false` оставляет `app('migrator')->paths()` свободным от vendor-путей `vaulter-ai`.

---

## 2. `tariffler` (`/home/vostrikov/projects/packages/tariffler`) — Задачи `P0.4`, `P4.1`, `P4.2`

### 2.1 Реальная базовая линия Git (2 worktree), слияние compat-веток и инфраструктурные фиксы (`A2 #14`, `A3 #8`)
1. **Точное состояние двух worktree одного репозитория на диске:**
   - `tariffler` (`work/E2.1` @ **`c3e708361aa1d06379781479d4985f1f4de5bccc`**): содержит `packages/core` и `packages/sponsorship` (каталога `packages/quotas` нет).
   - `tariffler-E3.1` (живой `HEAD` **`work/E4.2` @ `fe81c18720a7f2e4c3b6c3749b2927007911cae3`**): предками уже являются `work/E3.3` (`01d1d819`) и `work/E3.4` (`bddbbc8`); принятые E3.1, E3.2, E3.3, E3.4 (D5 window close) и E4.2 S11 (`SeatOccupancy.php`) **УЖЕ закоммичены здесь**!
   - Так как оба checkout являются worktree одного git-репозитория, в **`P0.4`** создаются **две разные compat-ветки**: **`chore/php86-pg19-compat-e2`** (от `c3e70836...`) и **`chore/php86-pg19-compat-e3`** (от `fe81c187...`), и их результирующие 40-hex коммиты фиксируются как **`TARIFFLER_E2_COMPAT_SHA`** (`!= c3e708361aa1d06379781479d4985f1f4de5bccc`) и **`TARIFFLER_E3_COMPAT_SHA`** (`!= fe81c18720a7f2e4c3b6c3749b2927007911cae3`)!
   - **Порядок P4.1 (выполняется ДО P4.6 / P6.1, чтобы все lock-файлы получили единый ABI Core+Sponsorship+Quotas!):**
     1. Слить **обе** compat-ветки `P0.4` в единую ветку `main` / `feat/edufy-integration-ready` и проверить в гейте:
        - `[ "$TARIFFLER_E2_COMPAT_SHA" != "c3e708361aa1d06379781479d4985f1f4de5bccc" ]`
        - `[ "$TARIFFLER_E3_COMPAT_SHA" != "fe81c18720a7f2e4c3b6c3749b2927007911cae3" ]`
        - `git merge-base --is-ancestor "$TARIFFLER_E2_COMPAT_SHA" HEAD`
        - `git merge-base --is-ancestor "$TARIFFLER_E3_COMPAT_SHA" HEAD`
        *(Гейт по старым базовым SHA недостаточен — он пропускает merge без compat-правок P0.4!)*
     2. Оставшуюся дельту выводить строго из живого **`git diff work/E2.1..work/E4.2`** и текущего состояния `packages/quotas` (НЕ переносить исторический WIP E3.3 и НЕ переписывать уже закоммиченные `SeatOccupancy.php`, D5 window close и E4.2 S11!). Довести непокрытые пробелы (`StorageGauge`, `trf_gauge_samples`/`trf_window_series`, `BillingRouteAdapter`, `packages/testkit`, единый D6 lock order, PG 19 тесты).
2. **Обязательный фикс `packman.schema.auto_load_migrations` во ВСЕХ ТРЁХ провайдерах:**
   - В `TarifflerServiceProvider.php:79` (`core`), `SponsorshipServiceProvider.php:19` (`sponsorship`) и `QuotasServiceProvider.php:19` (`quotas`) обернуть `$this->loadMigrationsFrom(...)` проверкой `Config::get('packman.schema.auto_load_migrations', true) === true`. Дополнительно зарегистрировать `SweepReservations` в `QuotasServiceProvider::boot()` (`if ($this->app->runningInConsole())`).
   - Тест-гейт: загрузить реальные 3 провайдера при `packman.schema.auto_load_migrations = false` и проверить, что `Migrator::paths()` не содержит ни одного пути `tariffler`.
3. **Инфраструктура PG 19 + PHP 8.6 (`packman.json`, `composer.json`, `scripts/with-postgres.sh`):**
   - Обновить `packman.json`: `"php": ">=8.4 <8.7"`, зарегистрировать `packages/sponsorship` (`axiomasoft/tariffler-sponsorship`, L2), `packages/quotas` (`axiomasoft/tariffler-quotas`, L2), `packages/testkit` (`axiomasoft/tariffler-testkit`, L4 dev).
   - Обновить `"php": ">=8.4 <8.7"` во всех `composer.json` и удалить эмуляцию `"config": {"platform": {"php": "8.4.0"}}` в корневом `composer.json`.
   - Обновить `scripts/with-postgres.sh:18`: `postgres:16-alpine` → `postgres:19-alpine` (через `TARIFFLER_PG_IMAGE="${TARIFFLER_PG_IMAGE:-postgres:19-alpine}"`), в CI-логе проверять фактический `PHP_VERSION` (`>= 8.6`) и `SHOW server_version_num` (`>= 190000`).

### 2.2 Единый полный порядок физических блокировок (D6) и разграничение состояний `held` / `dispatching` (Audit A2 #23)
- **Разграничение состояний:**
  - `ReservationState::Held` с истёкшей `lease_until` **НЕ был диспетчеризован** к внешнему провайдеру → `SweepReservations` безопасно освобождает такой холд (`expired`).
  - `ReservationState::Dispatching` и `ReservationState::PendingReconciliation` **могли породить внешний эффект** → **автоматическое освобождение ЗАПРЕЩЕНО!** При истечении `lease_until` у `dispatching` выполняется только `DispatchReservation::escalateExpiredDispatch()` (`dispatching -> pending_reconciliation`), а снятие/списание возможно только по доказанному `SettleUsage` или `release(..., noEffect: Ref)` с проверенным отсутствием эффекта.
- **Единый замороженный полный порядок физических блокировок (D6) во всех документах, командах и сервисах (`00-MASTER-PLAN`, `Spec 05`, `Spec 07`, `P4.1`, `P4.2`):**
  Логический порядок расходования по `rank` (primary → secondary → overage) **отделён** от физического порядка SQL-блокировок:
  1. **Advisory space/command lock** (`pg_advisory_xact_lock`)
  2. **`sorted(trf_reservations.id ASC)`** (`FOR UPDATE`, если команда работает с существующей резервацией — `settle`, `dispatch`, `renew`, `release`, `sweep`, `correct`)
  3. **`sorted(trf_pools.id / trf_pool_balances.pool_id ASC)`** (`FOR UPDATE`)
  4. **`sorted(trf_grants.id ASC)`** (`FOR UPDATE`)
  5. **`sorted(trf_pool_bindings.id / trf_binding_windows.id ASC)`** (`FOR UPDATE`, включая все spillover-пулы!)
  6. **`sorted(ancestor_sublimit_id ASC)`** (`FOR UPDATE`, все окна предков иерархии)
  7. **`sorted(trf_consent_windows.id ASC)`** (`FOR UPDATE`)
  8. **Outbox append** (`trf_outbox` / `trf_outbox_sequences`)
  *(Обязательный тест конкурентности: одновременные `reserve`, `settle`, `sweep`, `correct` на пересекающихся объектах при 0 дедлоков!)*

### 2.3 Семь чистых upstream PR (`P4.2`) — закрытие Audit A2 #23–#24 и Audit B2 #1

| PR | Пакет | Спецификация и обязательные инварианты |
|---|---|---|
| **PR-1** | `packages/core` | `FeatureEvaluation::$attributes = []`, `CoverageDecision::$meterPolicyRef = null`, `CoverageDecision::$evaluatedAttributes = []`; проброс в `DecideAccess::evaluate()`; фильтрация за `ExplainAccess::DETAILS`. Дефолты сохраняют 100% BC. |
| **PR-2** | `packages/core` | `DecideAccess::decideMany(AccessBatchQuery $query): array<string, CoverageDecision>`. **Обязательные инварианты:** (1) `AccessBatchQuery` сохраняет **ВСЕ** поля `AccessQuery` (`space`, `actor`, `beneficiary`, `featureKeys`, `serviceContext`, `effectiveAt`, `knownAt`, `knownEpoch`, `viewer`, `seller`, `environment`); (2) внешние вызовы `AuthorityVerifier` выполняются **ДО** открытия `REPEATABLE READ` PG-транзакции (недопустим сетевой I/O внутри SQL TX!); (3) внутри одной `REPEATABLE READ` транзакции `AuthorityHeads::check()` проверяет свежесть голов один раз на ключ с переиспользованием `AuthorityProof` только для совпадающего `(actor, beneficiary, serviceContext, action)`. Тесты: 100% равенство с одиночным `decide()`, исторический `knownEpoch`, смена authority между двумя шагами. |
| **PR-3** | `packages/quotas` | **Ordered Multi-Pool Spillover (`trf_pool_binding_pools`, Audit A2 #24):** `UNIQUE(space_id, binding_id, rank)`, `UNIQUE(space_id, binding_id, pool_id)`, составные FK `(space_id, binding_id)` и `(space_id, pool_id)` гарантируют принадлежность одному `space_id`, частичный unique `WHERE role = 'primary_included'` гарантирует не более одного primary, **`CHECK ((role = 'primary_included') = (rank = 1))`** запрещает `secondary` на `rank = 1` и `primary_included` на `rank > 1`, а **`DEFERRABLE INITIALLY DEFERRED` constraint trigger** гарантирует на момент `COMMIT`, что у каждого активного binding есть **ровно одна** строка `primary_included`! Обязательный backfill существующих `trf_pool_bindings` в `(rank = 1, role = 'primary_included')`. **Снапшот резервации:** `trf_reservation_parts` сохраняет неизменяемые `pool_id`, `rank`, `role`, `grant_id`, `binding_window_id`, `amount_minor` — возврат неиспользованного холда идёт строго по сохранённым частям в обратном порядке (`overage -> rank N -> ... -> rank 1`). Блокировки всегда в едином порядке D6 (§2.2). Обязательные тесты: создание пустой цепочки (fail at commit), удаление единственного primary (fail at commit), атомарная перестановка ролей внутри одной TX (pass!). |
| **PR-4** | `packages/sponsorship` + `packages/quotas` | **Hierarchical Sublimit Chain & Ancestor Coverage Binding:** `CoverageCandidate` и `CoverageDecision` получают `public array $coveragePath = []` (`list<CoverageHop>` от корня к листу); `ConfigureFunding::bindPool()` поддерживает `scope_mode: 'exact_leaf' | 'ancestor_hop'` с уникальностью `(space_id, pool_id, scope_ref, sublimit_key)`. В `ReserveUsage` все окна цепочки блокируются по D6 (§2.2, шаг 6 `ancestor_sublimit_id ASC`), лимит = `min(remaining_i)`, а полный набор затронутых `(hop, binding_window_id, amount_minor)` фиксируется в снапшоте резервации, чтобы `SettleUsage`, `Release` и `CorrectUsage` после закрытия окна, истечения гранта или смены иерархии работали детерминированно по замороженному снапшоту. |
| **PR-5** | `packages/quotas` | **`FundingCalendar` с cadence:** добавить `cadence` (`'daily' \| 'weekly' \| 'monthly' \| 'academic_year'`, дефолт `'monthly'` — сохраняет 100% старых period keys!), `weekStartDay` (`1..7`, дефолт `1` понедельник) и `anchorMonth` (`1..12`, дефолт `1` или `9` для `academic_year`), сохраняя `DST_POLICY = 'shift_forward_first_occurrence'`, `version`, `anchorDay`, `anchorTime`. Обязательные тесты: `29 февраля` високосного года, короткий месяц (`anchorDay = 31` в феврале/апреле), весенний и осенний DST-переходы, обратная совместимость существующих monthly period keys. |
| **PR-6** | `packages/quotas` | **`PoolMode::Capacity` & `CapacityOccupancy`:** таблица `trf_capacity_allocations(space_id, pool_id, holder_ref, operation_key, amount_minor, released_at, UNIQUE(space_id, pool_id, operation_key))` + `CHECK (used_minor >= 0)` на `trf_pool_balances`. Методы `reserveCapacity(CommandIdentity, poolId, holderRef, deltaMinor, expectedVersion)` и `releaseCapacity(CommandIdentity, poolId, holderRef, originalOperationKey, expectedVersion)`: повторный release идемпотентно возвращает исходный receipt и **НИКОГДА не освобождает чужую ёмкость**! |
| **PR-7** | `packages/quotas` | **Split-Phase Transactional Participation SPI для ВСЕХ 4 команд квот — закрытие `UsageStore::outsideTransaction()` (Audit B2 #1, A5 #1, A5 #20!):** публичные `ReserveUsage::reserve()`, `DispatchReservation::authorizeDispatch()`/`renew()`/`release()`, `SettleUsage::settle()`/`record()` и **`CorrectUsage::correct()`** вызывают `UsageStore::outsideTransaction()` (в т.ч. внутри `authorizeRevision()`) и падают с `Usage commands require an independent commit` при запуске внутри хостовой Wire-транзакции (`PostgresIdempotencyRegistry::runCommand()`). Добавить явный 2-фазный SPI на **ВСЕХ ЧЕТЫРЁХ** командах с реальными upstream-сигнатурами и типами возврата (`ReservationReceipt` / `AllocationResult`, **НИКОГДА** голый `CommandReceipt`!):<br>1. `ReserveUsage::prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): PreparedReserveCommand` (Tx0) → `executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt` (внутри TX хоста);<br>2. `DispatchReservation::prepareDispatch(...)` *(+ `prepareAuthorize`/`prepareRenew`/`prepareRelease`)* → `executePreparedDispatch(PostgresConnection $db, PreparedDispatchCommand $prepared): ReservationReceipt`;<br>3. `SettleUsage::prepareSettle(CommandIdentity, AccessQuery, string $reservation, UsageFact): PreparedSettleCommand` → `executePreparedSettle(PostgresConnection $db, PreparedSettleCommand): AllocationResult` **И** `SettleUsage::prepareRecord(CommandIdentity, AccessQuery, PreapprovedBasis, UsageFact): PreparedRecordCommand` → `executePreparedRecord(PostgresConnection $db, PreparedRecordCommand): AllocationResult` *(используется `commerce.reservations.record_overdraft_v2`!)*;<br>4. **`CorrectUsage::prepareCorrection(CommandIdentity $identity, AccessQuery $query, UsageFact $replacement, Ref $reason): PreparedCorrectionCommand`** *(запускает `authorizeRevision()` строго в Tx0!)* → **`executePreparedCorrection(PostgresConnection $db, PreparedCorrectionCommand $prepared): AllocationResult`** *(блокирует fact + windows + вызывает `correctLocked()` внутри `CommandJournal::runInTransaction()` БЕЗ `outsideTransaction()`, используется `commerce.reservations.refund_v2`!)*<br>Во всех `executePrepared*()` повторно проверяется `AuthorityHeads::check()` / `checkProof(..., lock: true)` под D6-блокировками; SQLSTATE `40001`/`40P01`/`55P03` пробрасываются наверх владельцу внешней транзакции ДО перехвата в `WireKernel`! Существующие однофазные методы остаются 100% BC (внутри вызывают `prepare*()` → открывают TX → `executePrepared*()`). |

---

## 3. `billium` (`/home/vostrikov/projects/packages/billium`, `4eec4883`) — Задачи `P0.4` и `P4.3`

### 3.1 PR-0 [P0-BLOCKER, обязателен до P5.1!]: Конфигурируемая owner-схема (0 объектов и 0 runtime-запросов к `public`!) (Audit A2 #1)
По статическому аудиту `billium/packages/` найдены не только **2 214 вхождений `public.billium_*`** в 29 миграциях, 49 файлах `core/modules/*/src/`, 2 файлах `server/src/` и валидаторе `RuntimeGrants::OBJECT`, но также **два критических runtime-класса в `core/src/`** с динамическим/каталожным хардкодом `public`:
- **`Billium\Core\Internal\Runner\LockSet`** (`packages/core/src/Internal/Runner/LockSet.php:133,137`):
  - L133: `'SELECT lock_key FROM public."'.$request->guardedRoutine.'"(?::bigint[], ?::text, ?::text, ?::boolean)'`
  - L137: `'SELECT '.$column.' AS lock_key FROM public."'.$request->table.'" WHERE ...'`
  *(Обычный `grep public\.billium_` НЕ ловит эти строки, и первая же финансовая блокировка в схеме `commerce` падает!)*
- **`Billium\Core\Database\OnlineDdl`** (`packages/core/src/Database/OnlineDdl.php:48,60` и `indexStatus()`):
  - L48: regex `CREATE INDEX CONCURRENTLY` разрешает только опциональный префикс `public\.` (отвергает `commerce.<indexName>`!).
  - L60: `'DROP INDEX CONCURRENTLY IF EXISTS public.'.$indexName` (не удаляет невалидный concurrent index в `commerce`!).
  - `indexStatus()`: фильтрует `pg_namespace.nspname = 'public'` вместо конфигурируемой схемы!

- **Точное решение в upstream `billium`:**
  1. Добавить в `packages/core/config/billium.php` и закрытый allowlist `BilliumOptions::TOP_KEYS` ключ `'schema' => env('BILLIUM_SCHEMA', 'public')` (валидация PG-идентификатора `/\A[a-z_][a-z0-9_]{0,62}\z/`, дефолт `'public'` для 100% BC).
  2. Ввести единый `Billium\Platform\Database\SchemaQualifier` (резолвит `{$schema}.billium_*`, квалифицирует идентификаторы и генерирует `SET search_path = {$schema}, pg_catalog` внутри PL/pgSQL функций/триггеров).
  3. Заменить все 2 214 вхождений `public.billium_` на динамическую квалификацию из `SchemaQualifier` во всех **29 миграциях**, всех **51 runtime-файлах** (`49` core/modules + `2` server) и обновить `RuntimeGrants::OBJECT` для приёма конфигурируемой схемы `<schema>.billium_*`.
  4. **Параметризовать `LockSet.php:133,137`** (передавать валидированную схему из `SchemaQualifier` для обеих веток: guarded routine и прямой таблицы!) и **`OnlineDdl.php:48,60,indexStatus()`** (принимать конфигурируемую схему с дефолтом `'public'`, обновлять regex, `DROP INDEX CONCURRENTLY IF EXISTS {$schema}.{$indexName}` и `n.nspname = ?`!).
  5. **Расширенный статический `grep` и живые приёмочные тесты в схеме `commerce`:**
     - Расширить `grep` на ВСЕ `packages/core/src/`, `packages/core/modules/`, `packages/core/database/`, `packages/server/src/` (проверяя 0 хардкода `public\.` и `nspname = 'public'` вне дефолтов опций!).
     - Полная установка Billium под ролью `commerce_migrator` с `billium.schema = 'commerce'` создаёт **0 объектов `public.billium_*`** в `pg_class`/`pg_proc`/`pg_trigger` и проходит `tools/bin/db verify` V2.
     - **Живой тест `LockSet` в схеме `commerce`:** реальный захват блокировок и через `guardedRoutine` (L133), и через прямую таблицу (L137) при нуле объектов в `public`.
     - **Живой тест `OnlineDdl` в схеме `commerce`:** создание валидного concurrent index И восстановление преднамеренно невалидного concurrent index (`pg_index.indisvalid = false` → `DROP INDEX CONCURRENTLY` + повторный `CREATE INDEX CONCURRENTLY`) внутри `commerce`!

### 3.2 PR-1: Ревизия спецификации `2027-01` и единица `'credit'`
1. **`packages/contracts/`:**
   - Создать `packages/contracts/resources/spec/2027-01/{envelopes.json,schemas.json}` (на базе `2026-12` + добавление `'credit'` в `$defs/p4Unit` и `$defs/unit`).
   - Обновить **`Billium\Contracts\Contracts\SpecRevision`** (`packages/contracts/src/Contracts/SpecRevision.php`): `CURRENT = '2027-01'`, `SUPPORTED = ['2026-10', '2026-12', '2027-01']`, добавить криптографический SHA-256 дайджест в `HASHES['2027-01']`.
   - Обновить **`Billium\Contracts\Contracts\Codec::UNITS_BY_REVISION`** (`packages/contracts/src/Contracts/Codec.php:46`): добавить `'2027-01' => ['call', 'seat', 'byte', 'member', 'second', 'event', 'token', 'credit']`; проверять, что `'credit'` отклоняется в `2026-10` и `2026-12`.
   - Добавить эталонные векторы по реальному корневому пути **`fixtures/vectors/revisions/2027-01/`** (зеркально к `fixtures/vectors/revisions/2026-12/`: `capabilities/capabilities-v2.json`, `usage/metric-credit.json`, `rating/price-credit-scale4.json`) и синхронизировать `packages/contracts-dart`.
2. **`UsageFactV2` + `Rating` со scale 4:**
   - Проверить канонический `UsageFactV2` (`value`, `metricVersion`, `metricDigest`, `interval`, `provenance`) со scale-4 minor units от intake до rating, исключая двойное умножение на `10_000`.

### 3.3 PR-2: Закрывающие документы (`act`, `upd`), `issueClosingDocument()` и `billium_document_delivery`
1. **`DocumentType` + DDL:** добавить `Act = 'act'` и `UniversalTransfer = 'upd'` в `Billium\Documents\Enums\DocumentType`; forward-only миграция обновляет `CHECK`-ограничения `document_type IN ('invoice','credit_note','correction','act','upd')` на `<schema>.billium_document_finalization`, `billium_document_series`, `billium_document_legal`, плюс опциональный `linked_invoice_ref text NULL` на `billium_document_legal` (с проверкой существования в той же `(seller_ref, environment)`).
2. **`LegalDocumentIssuer::issueClosingDocument(IssueClosingDocument $command): StoredOutcome`:**
   - Публичный `issueInvoiceDocument()` привязан к ledger AR-проводке; для акта/УПД добавляется отдельная идемпотентная операция `issueClosingDocument()`, привязываемая к уже выставленному счёту (`linked_invoice_ref`, `environment IN ('test', 'live')` — **НИКОГДА `'sandbox'`**!), выдающая беспробельный номер собственной серии (`АКТ-...`, `УПД-...`) и замороженный снапшот **БЕЗ создания второй AR-проводки в ledger**, с чёткими правилами `void`/`correction` закрывающего документа.
3. **Таблица `<schema>.billium_document_delivery` (`BIGINT` FK!):**
   - PK `billium_document_legal(id)` имеет тип **`BIGINT GENERATED ALWAYS AS IDENTITY`** (`2026_12_01_600002_create_billium_documents_series_and_legal_issue.php:37`), а НЕ `UUID`!
   - Колонка внешнего ключа ОБЯЗАНА быть **`legal_document_id BIGINT NOT NULL REFERENCES <schema>.billium_document_legal(id)`** (с проверкой совпадения `seller_ref` и `environment`!).
   - Хранит `attempt_key` (идемпотентность), `channel`, `external_envelope_id`, `status IN ('queued','sent','delivered','signed','rejected','failed')`, `signed_at`, `rejection_reason`, с монотонной матрицей переходов, устойчивой к повторным и запоздалым callback'ам от провайдера ЭДО.

---

## 4. `commerz` (`/home/vostrikov/projects/packages/commerz`, `0113fa6b`) — Задачи `P0.4` и `P4.4`

### 4.1 `P0.4`: PHP 8.6 + `brick/math ^1.0`
- Расширить `"php": ">=8.4 <8.7"` и `"brick/math": "^0.14.2 || ^0.15 || ^0.16 || ^0.17 || ^1.0"` во всех `composer.json`.
- Сохранить тестовую матрицу на предыдущей поддерживаемой ветке `brick/math` И добавить совместную Composer-установку с принудительным `brick/math:1.0.*` на PHP 8.6 + PG 19.

### 4.2 `P4.4`: Модель Checkout Group с сохранением ORD-01 и точной line-attributed бухгалтерией (Audit A2 #26, #27)
В текущем `commerz` есть два жёстких блокера multi-seller checkout:
1. **`ORD-01`** (`packages/sales/database/migrations/2026_10_14_100002_create_commerz_order_tables.php:57`): `$this->unique($table, 'cart_id')` запрещает более одного заказа на корзину!
2. **`OrderPlacement`** (`packages/sales/src/Checkout/Internal/OrderPlacement.php:88,179,200-204`): `place(): OrderView` и `OperationReceipts` ожидают ровно один `['order_id' => ...]`, а `count($splits) > 1` отклоняется с `sales.multi_seller_split_unsupported`.

**Чистое upstream-решение в `packages/sales`:**
1. **Схема БД с истинной PG-гарантией взаимной исключительности single vs group checkout и кросс-корзинной изоляции (ORD-01, `A3 #15` + `B3 #33` + `A4 #12`!):**
   - Добавить таблицу **`<prefix>cart_placements`** с **`UNIQUE (cart_id, mode)`** и **составными прямыми FK** на `(id, cart_id)` (гарантирует на уровне PostgreSQL — даже при обходе координатора прямым SQL! — что одна корзина имеет строго один режим `'single'` ИЛИ `'group'`, И что `order_id` / `order_group_id` в `cart_placements` принадлежит ровно ТОЙ ЖЕ `cart_id`!):
     ```sql
     CREATE TABLE <prefix>cart_placements (
         cart_id uuid PRIMARY KEY REFERENCES <prefix>carts(id) ON DELETE RESTRICT,
         mode text NOT NULL CHECK (mode IN ('single', 'group')),
         order_id uuid NULL UNIQUE,
         order_group_id uuid NULL UNIQUE,
         UNIQUE (cart_id, mode),
         CHECK ((mode = 'single' AND order_id IS NOT NULL AND order_group_id IS NULL)
             OR (mode = 'group'  AND order_group_id IS NOT NULL AND order_id IS NULL)),
         FOREIGN KEY (order_id, cart_id)
             REFERENCES <prefix>orders (id, cart_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED,
         FOREIGN KEY (order_group_id, cart_id)
             REFERENCES <prefix>order_groups (id, cart_id) ON DELETE RESTRICT DEFERRABLE INITIALLY DEFERRED
     );
     ```
   - Добавить таблицу `<prefix>order_groups(id uuid PK, cart_id uuid NOT NULL UNIQUE, ..., placement_mode text GENERATED ALWAYS AS ('group') STORED, UNIQUE(id, cart_id), FOREIGN KEY (cart_id, placement_mode) REFERENCES <prefix>cart_placements(cart_id, mode) ON DELETE RESTRICT)`!
   - Миграция ORD-01 на `<prefix>orders`:
     - Добавить `order_group_id uuid NULL`, `seller_ref text NULL` и генерируемую колонку **`placement_mode text GENERATED ALWAYS AS (CASE WHEN order_group_id IS NULL THEN 'single' ELSE 'group' END) STORED`**!
     - Добавить **`UNIQUE (id, cart_id)`** (цель для составного прямого FK `(order_id, cart_id)` из `<prefix>cart_placements`, `A4 #12`!) и **`FOREIGN KEY (cart_id, placement_mode) REFERENCES <prefix>cart_placements(cart_id, mode) ON DELETE RESTRICT`** (гарантирует на уровне PG, что одиночный заказ допустим ТОЛЬКО при `cart_placements.mode = 'single'`, а групповой — ТОЛЬКО при `mode = 'group'`, полностью исключая одновременное существование single order и order group для одного `cart_id` даже при прямом SQL!).
     - **Обязательный `seller_ref NOT NULL` для всех grouped orders (закрывает обход уникальности через `NULL`!):** `CHECK (order_group_id IS NULL OR (seller_ref IS NOT NULL AND btrim(seller_ref) <> ''))`.
     - Заменить глобальный `UNIQUE(cart_id)` на:
       - частичный `UNIQUE(cart_id) WHERE order_group_id IS NULL`,
       - `UNIQUE(order_group_id, seller_ref) WHERE order_group_id IS NOT NULL` (ровно один дочерний заказ на продавца в группе!),
       - **`UNIQUE(order_group_id, seller_ref, id)`** (цель для составного FK аллокаций!),
       - **составной FK `(order_group_id, cart_id) REFERENCES <prefix>order_groups(id, cart_id)`** (гарантирует, что `cart_id` дочернего заказа совпадает с `cart_id` группы!).
   - **Обязательные прямые SQL негативные тесты (`A3 #15`, `A4 #12`):** в обход координатора попытаться: (a) вставить и одиночный заказ (`order_group_id IS NULL`), и строку `<prefix>order_groups` для одного `cart_id` → PostgreSQL отклоняет по `FOREIGN KEY (cart_id, placement_mode)`; (b) для двух корзин A и B указать в `cart_placements(cart_id=A)` чужой `order_B` (или `order_group_B`) → PostgreSQL отклоняет на `COMMIT` с `23503 foreign_key_violation` по составному FK `(order_id, cart_id)` / `(order_group_id, cart_id)`!
   - Добавить таблицу `order_group_allocations(id uuid PK, order_group_id uuid NOT NULL, order_id uuid NOT NULL UNIQUE, seller_ref text NOT NULL, currency char(3), subtotal_minor bigint, discount_minor bigint, delivery_minor bigint, tax_minor bigint, total_minor bigint, captured_minor bigint NOT NULL DEFAULT 0, refunded_minor bigint NOT NULL DEFAULT 0, UNIQUE(order_group_id, seller_ref))` с **составным FK `(order_group_id, seller_ref, order_id) REFERENCES orders(order_group_id, seller_ref, id)`** (привязывает продавца аллокации к точному дочернему заказу этой группы!).
2. **Типизированный API без поломки `Checkout::place()` и строгий порядок вставок (A5 #19!):**
   - **Обязательный порядок SQL-вставок внутри транзакции (из-за того, что прямые FK на `<prefix>cart_placements` — `DEFERRABLE INITIALLY DEFERRED`, а обратные FK `(cart_id, placement_mode)` на `<prefix>order_groups` и `<prefix>orders` — НЕотложенные `IMMEDIATE`!):**
     - **Одиночный checkout (`Checkout::place()`):** сначала вставляется **`<prefix>cart_placements (cart_id, mode='single', order_id, order_group_id=NULL)`** (прямой FK на `<prefix>orders (id, cart_id)` отложен до `COMMIT`), ЗАТЕМ вставляется **`<prefix>orders`** (обратный immediate FK на `cart_placements(cart_id, mode)` проходит сразу!).
     - **Групповой checkout (`Checkout::placeGroup()`):** сначала вставляется **`<prefix>cart_placements (cart_id, mode='group', order_id=NULL, order_group_id)`** (прямой FK на `<prefix>order_groups (id, cart_id)` отложен до `COMMIT`), ЗАТЕМ вставляется **`<prefix>order_groups`** (обратный immediate FK на `cart_placements(cart_id, mode)` проходит сразу!), ЗАТЕМ N дочерних **`<prefix>orders`**, и ЗАТЕМ N строк **`<prefix>order_group_allocations`**! На `COMMIT` проверяется отложенный прямой FK `(order_group_id, cart_id) -> <prefix>order_groups (id, cart_id)`.
   - `Checkout::place(PlaceOrder $command): OrderView` остаётся **неизменным** (100% BC; сначала пишет `cart_placements(mode='single', order_id=...)`, затем `orders`).
   - Добавить **`Checkout::placeGroup(PlaceOrder $command): PlacedOrderGroup`** (`groupId`, `orders: non-empty-list<OrderView>`, `allocations`, `total`), сначала записывающий `cart_placements(mode='group', order_group_id=...)`, затем `order_groups`, затем дочерние `orders` и `order_group_allocations`, и receipt `['order_group_id' => ..., 'order_ids' => [...]]`; декодер receipts продолжает читать исторические записи `['order_id' => ...]`.
   - Добавить флаг **`'multi_seller_split' => false`** в `packages/sales/config/commerz-sales.php` (`checkout.multi_seller_split`) и в строгий allowlist `Commerz\Sales\Configuration\SalesOptions::CHECKOUT_KEYS`.
3. **Валидация разбиения, line-attributed бухгалтерия и `Money::$amountMinor` (Audit A2 #27!):**
   - Результат `OrderSplitterPort::split(QuoteResult): non-empty-list<non-empty-list<string>>` проверяется как **полное непересекающееся разбиение** точного множества `$quote->lines` ID (каждая строка присутствует ровно 1 раз; нет дублей, пропусков и неизвестных ID; все строки одного подсписка имеют один непустой доверенный `$line->sellable->sellerRef`).
   - **Сначала суммируются атрибутированные строкам компоненты по каждому продавцу:** `QuotedLine::$adjustments` и `QuotedLine::$taxLines` (`QuotedLine.php:31`) относятся строго к своему продавцу (налог по ставке 22% или освобождение 0% и скидка на конкретную строку НИКОГДА не перераспределяются на другого продавца!).
   - **Про-рата с наибольшим остатком (largest-remainder kopek) распределяет ТОЛЬКО остаток уровня заказа:** order-level скидки, order-level доставка и order-level налоговый остаток.
   - **Все инвариантные сверки используют реальное поле `Money::$amountMinor` (`Money.php:17`, НЕ `$money->amount`!) и равенство кода валюты (`$currency->code`):**
     - `sum(child.subtotal_minor) === $quote->subtotal->amountMinor`
     - `sum(child.discount_total_minor) === $quote->discountTotal->amountMinor`
     - `sum(child.delivery_total_minor) === $quote->deliveryTotal->amountMinor`
     - `sum(child.tax_total_minor) === $quote->taxTotal->amountMinor`
     - `sum(child.total_minor) === $quote->total->amountMinor` и `sum(allocations.allocated_minor) === $quote->total->amountMinor` (при одинаковом `currency->code`!).
   - Резервирование стока (`StockReservations`) и потребление промокодов (`PromotionUsage`) выполняются **ровно один раз** на уровне checkout group / конкретных строк.
   - **Обязательные тесты:** (1) конкурентные `Checkout::place()` vs `Checkout::placeGroup()` на одной корзине с разными ключами идемпотентности (ORD-01: ровно один побеждает); (2) два продавца с разными налоговыми ставками (напр. 0% и 22%) и строковой скидкой только на одного продавца; (3) частичный capture/refund/cancel одного дочернего заказа, остаточная копейка на 3 продавца, повторный replay.

---

## 5. `sockit` (`/home/vostrikov/projects/packages/sockit`, `cdfc50dd`) — Задачи `P0.4` и `P4.5`

### 5.1 `P0.4`: PHP 8.6 + PG 19
- Обновить `packages/testkit/composer.json` (и корневой/подпакеты) до `"php": ">=8.4 <8.7"`, прогнать полный PG 19 тест-сьют.

### 5.2 `P4.5`: Четыре чистых upstream-доработки (Audit A2 #28)
1. **`Posts::readMany(OperationHandle $handle, array $resources): array<string, ?PostView>` (`packages/posts/src/Posts.php`, Audit A2 #28):**
   - Принимает `OperationHandle $handle` и `list<ResourceRef> $resources` (точно как `Posts::read(OperationHandle, ResourceRef)`, а НЕ голые глобальные ID с отдельным `$viewer`!).
   - **Канонический скалярный ключ карты результата:** **`"{$ref->panel->value}:{$ref->kind->value}:{$ref->id}"`** (НИКОГДА массив `$ref->toWire()`, который PHP не может использовать как ключ массива!).
   - Валидирует batch limit (`1..200`), дедуплицирует `ResourceRef` по каноническому скалярному ключу.
   - **Постоянное число SQL-запросов O(1) с сохранением семантики двойной проверки `PostStore::guardedView()`:**
     - НЕ вызывает одиночный `PostStore::guardedView()` в цикле (он делает 2× `admitted()` на элемент → `2N` запросов!).
     - Реализует пакетный **batch pre-admission** (`WHERE id = ANY(...)` + пакетная оценка `AudienceGate`) → материализация `PostView` (вкл. `MediaResolver::associate(OperationHandle, MediaReference)`) → пакетный **batch post-materialization re-check** (`WHERE id = ANY(...)` + повторная оценка `AudienceGate` и сверка `$current === $row && $admission->isCurrent() && $currentAdmission->isCurrent()`): строго O(1) SQL-раундтрипов независимо от размера батча!
   - Возвращает `null` для скрытых, удалённых, стёртых или изменившихся между pre- и post-check ресурсов без утечки факта их существования.
   - Обязательные тесты: утверждение константного числа SQL-запросов на батчах из 1 и 50 постов + негативный тест изменения видимости между pre- и post-check (`null`).
2. **Завершение `OutboxRelay::guard()` через SPI модульного lookup (`packages/core/src/Operations/OutboxRelay.php:178-183`):**
   - Ввести в `CorePlugin` Packman-слот `OutboxResourceGuard` (`SlotKind::Handler`), реализуемый в `PostsPlugin`, `GroupsPlugin`, `ReactionsPlugin`.
   - Вместо текущего fail-closed `if ($resource != $current->resource()) throw ContentHidden`, `OutboxRelay::guard()` вызывает зарегистрированный lookup для ресурса payload **внутри короткой локальной owner SQL-транзакции (НОЛЬ внешнего I/O под owner lock!)**, сверяя `sourceInstallation`, `sourceGeneration`, `surface_incarnation`, `privacy_revision` и видимость.
   - Обязательные тесты: смена видимости между enqueue и delivery, удалённый ресурс, чужая `installation`, отсутствие lookup-обработчика (quarantine), запрет сетевых вызовов под lock.
3. **Физическое стирание P9 (`erase`) с соблюдением `body_retained` CHECK:**
   - В `packages/posts/src/Internal/InitialSchema.php:48` constraint `body_retained` требует `(body IS NOT NULL) = (content_state = 'retained')`! Запись `body = ''` при `content_state = 'erased'` **нарушает CHECK и откатывает транзакцию**!
   - Корректная семантика `erase` (только через систему/erasure authority с `MutationAuthorityFence` proof):
     - Обновляет `posts`: **`body = NULL`** (SQL `NULL`!), `media_refs = '[]'`, `content_state = 'erased'`, `erased_at = clock_timestamp()`, `visibility = 'deleted'`.
     - В таблице `post_revisions`: очищает `body = NULL` и `media_refs = '[]'` во всех существующих исторических ревизиях поста, **сохраняя их исходное поле `action`** (аудит-история `create`/`edit`/`publish` не затирается!), и добавляет **ровно одну** финальную ревизию с `action = 'erase'`, `body = NULL`, `media_refs = '[]'`.
     - Добавить фасад `SubjectEraser::eraseSubject(OperationHandle $handle, ActorRef $subject)` (идемпотентное стирание постов, реакций и членства субъекта).
     - Обязательные тесты: проверка реальных строк после `erase`, повторный вызов `erase`, гонка `erase` vs `edit`.
4. **Не-`public` схема PostgreSQL в генерации и применении миграций:**
   - `StorageIdentityResolver` (`packages/core/src/Schema/Internal/StorageIdentityResolver.php`) уже поддерживает объявленную схему, а команда лежит в `packages/core/src/Internal/Console/PanelMigrationsCommand.php` (с `--upgrade` и `--dry-run`).
   - Сначала зафиксировать падающий upstream-тест «`sockit:make-panel --schema=custom_schema` → `sockit:panel:migrations` → реальный `migrate` в не-`public` схему PG 19», исправить конкретный слой генерации DDL/FK/индексов под объявленную схему.
   - **Флаг `--admission-guard` в upstream SocKit НЕ добавляется!** Edufy-специфичная проверка `OwnerAdmission` остаётся исключительно в owner-обёртке `modules/community/Social/` внутри репозитория `edufy`.

---

## 6. `chatom` (`90f17f45`) и `tenant` — Задача `P0.4`

- **`chatom` (`/home/vostrikov/projects/packages/chatom`):**
  - Обновить `"php": ">=8.4 <8.7"` в `composer.json` и проверить совместимость с `axiomasoft/packman-plugins ^0.1.2`, PG 19 и `integrations/agentools-chatom` (версия core в `private-packages.json`: `"1.0.0"`, совпадающая с требованием `axiomasoft/chatom:^1.0` в `forum`/`poll`/`voice-message`!).
  - Подтвердить тестом, что `SchemaBootstrap::boot()` (`packages/core/src/Schema/Internal/Bootstrap/SchemaBootstrap.php:54`) соблюдает `packman.schema.auto_load_migrations = false` (ноль путей `chatom` в Laravel Migrator после boot).
  - Граница ответственности стирания: `Chatom\Messages\Contracts\MessagePurgeMemberV2` является callback'ом очистки host-данных для **одного** уже допущенного к purge сообщения; оркестрация полного стирания по субъекту (`ChatomMessengerDriver::erase()`, проверка `platform.subject_erasure.authorize`, retention/hold, перечисление всех spaces) реализуется в owner-протоколе модуля `Messenger` в Edufy (а не перегрузкой `MessagePurgeMemberV2` в upstream).
- **`tenant` (`/home/vostrikov/projects/packages/tenant`):**
  - Обновить `"php": ">=8.4 <8.7"`, прогнать все unit и `laravel-scoped` PG 19 тесты (включая `ContextRequestBoundary`, `FacilitiesValidator`, `ExtensionRef` с `CapabilityId` формата `vendor:name` и camelCase `refs`).
