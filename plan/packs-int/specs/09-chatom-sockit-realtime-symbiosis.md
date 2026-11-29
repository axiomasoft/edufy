# Спецификация 09 — Модернизация `Chatom`, интеграция `SocKit` и Realtime/Tariff-симбиоз (`apps/community`)

Эта спецификация устраняет историческую путаницу вокруг `SocKit` vs `community-realtime`, обновляет отстающий `Chatom`, внедряет `SocKit` в `community/Social` и связывает чат, соцсеть, `laravel/reverb`, `Vaulter`, `Moderation`, `Notifications`, `Tariffler` и `Showcase` в единую систему с сохранением строгих границ модулей и `PrivacyFloor`.

---

## 1. Устраняемые архитектурные расхождения

1. **Разделение `SocKit` и `community-realtime`:** `SocKit` — это Social-движок (`posts`, `groups`, `reactions`), а процесс `community-realtime` в `tools/bin/compose-prod` разблокируется подключением **`laravel/reverb`** + явной конфигурацией `apps/community/config/broadcasting.php` и `reverb.php`.
2. **Апгрейд `Chatom` (`909d11e` → `90f17f453` + PHP `<8.7` + Packman `0.1.2` + версия `axiomasoft/chatom: "1.0.0"`):**
   - Удалён `Chatom\Plugins\Contracts\Plugin` → **`MessengerChatomPlugin`** переходит на `implements Packman\Plugins\Contracts\Registry\ExtensionPlugin, Chatom\Plugins\Contracts\ChatomExtension`.
   - `packman.schema.auto_load_migrations = false` строго соблюдается.
   - Добавлены `chatom_message_hides`, `chatom.audit`, `chatom.search_projection`; `mention`-узел требует `{actorType, actorId}`.
3. **Расширение `msg_bridge_events.event_id`:** с `CHAR(26)` (ULID) до `VARCHAR(64)` для приёма 36-символьных UUIDv7 из `SocKit OutboxRelay` (эталон миграции: [examples/migrations/edufy_msg_bridge_events_widen_event_id.php](../examples/migrations/edufy_msg_bridge_events_widen_event_id.php)).

---

## 2. Модернизация `Chatom`, `MessengerChatomPlugin` и выделенный протокол стирания субъекта (`P8.1`, `Audit B2 #5, #51`)

### 2.1 Пакеты и `config/chatom.php` (`Audit A2 #12; B #13`)
- В `apps/community/composer.json`: `axiomasoft/packman` (`packages/core`), `packman-plugins`, `packman-schema`, `packman-panels`, `axiomasoft/chatom` (версия **`"1.0.0"`**, требуемая `chatom-forum`/`chatom-poll`/`chatom-voice-message`!), `axiomasoft/chatom-forum`, `axiomasoft/chatom-poll`, `axiomasoft/chatom-voice-message`, `laravel/reverb`.
- **`apps/community/config/chatom.php`** (эталон: [examples/config/chatom.edufy.php](../examples/config/chatom.edufy.php)):
  - **`spaces => [\Chatom\Forum\ForumSpaceProvider::class]`** — строго список FQCN `ChatSpaceProvider` (выживает после `php artisan config:cache`; ассоциативные массивы и замыкания запрещены!).
  - **`default_space => null`** (оставляет встроенный `DefaultSpaceProvider` для `chatom_*`, либо FQCN хост-провайдера).
  - **`channel_types`** в конфиге содержит **только массивы определений** (`ChannelTypeDefinition::fromArray`); кастомные классы типов каналов регистрируются программно через `PluginRegistrar::channelType()`.
  - Гейт `P8.1`: загрузка с `php artisan config:cache` + проверка обоих приватных действий `messenger.hide` и `messenger.release-held`.

### 2.2 Точная миграция `MessengerChatomPlugin` (`Audit B2 #51`)
Эталон: [examples/php/community_chatom_plugin_and_sockit_driver.php](../examples/php/community_chatom_plugin_and_sockit_driver.php).
- `manifest()` возвращает `new PluginManifest(id: 'edufy.messenger', version: '1.0.0', requires: ['chatom.core'], databases: ['pgsql'])` (**единая версия `'1.0.0'`** во всех спецификациях, карточках и примерах; аргумента `name` в `PluginManifest` нет!).
- `contribute(Chatom\Plugins\PluginRegistrar $registrar)` переносит **все** существующие определения Edufy в объектном API:
  - `NodeDefinition::make(FileReferenceCodec::SLUG)->codec(FileReferenceCodec::class)->reference(ReferencePolicy::Reference)->interactive(FileReferenceProjector::class)`
  - `StageDefinition` для `edufy.validate-file-references` (`message.send`, `Phase::Validate`, `after(CoreStages::VALIDATE_CONTENT)`) и `edufy.validate-file-reference-edit` (`message.edit`, `Phase::Validate`, `after(CoreStages::VALIDATE_EDIT)`)
  - `OutboxConsumerDefinition(NativeMessengerEvents::KEY, NativeMessengerEvents::class)`
  - `OperationDefinition` для `messenger.hide` и `messenger.release-held` со **всеми 4 фазами** `[Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist]` (`Effects::Db` на `Persist`, `Effects::None` на остальных).
- **DAG зависимостей (`Audit B #53`):** стадия `ValidateTariffEntitlementStage` регистрируется **ТОЛЬКО в `P8.4`** (после готовности `Tariffler` и `commerce.entitlements.check_many`), а НЕ в `P8.1`!
- **Точная негативная проверка удаления старого интерфейса (`Audit B2 #51`):**
  Модули Edufy лежат на ДВУХ уровнях вложенности (`modules/<service>/<Module>/src`)! Гейт ОБЯЗАН строить список реальных production PHP-файлов точным шаблоном и проверять `count > 0` ДО поиска запрещённых импортов:
  ```bash
  set -euo pipefail
  mapfile -t PROD_PHP < <(git ls-files -- 'modules/*/*/src/*.php' 'modules/*/*/src/**/*.php' 'apps/*/src/*.php' 'apps/*/src/**/*.php')
  test "${#PROD_PHP[@]}" -gt 0
  if grep -En 'Chatom\\Plugins\\Contracts\\Plugin\b' "${PROD_PHP[@]}"; then
    echo "FAIL: legacy Chatom Plugin interface still referenced" >&2
    exit 1
  fi
  ```
- Управляемая миграция `2026_12_10_000100_install_chatom_schema.php` (под `Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute')`) устанавливает фактический каталог таблиц `chatom_*` + `forum_*` и синхронизирует `architecture/manifests/data-ownership.json` (с чистым C10 teardown на одноразовой БД).

### 2.3 Выделенный owner-контракт `platform.subject_erasure.authorize` и реальный `ErasurePortResult` (`Audit B2 #5; Audit B3 #5`)
`Chatom\Messages\Contracts\MessagePurgeMemberV2` — это лишь callback очистки собственных данных одного сообщения внутри уже разрешённого purge, а существующая операция `platform.transcript_cleanup.authorize` проверяет grant/token/hash конкретного задания очистки технических копий расшифровок в школьной области и **НЕ удостоверяет право стереть все первичные сообщения субъекта в `default` и `forum`!**
Для закрытия этого пробела в `P8.1` (Write Set расширен на `modules/platform/Platform` + `contracts/platform/http/v1/`!):
1. **Выделенный owner-контракт `platform.subject_erasure.authorize`** (`POST /internal/v1/subject-erasure/authorize`, `kind: "query"`, владелец **`Platform`**):
   - Запрос: `request_id` (UUID), `subject_user_id` (UUID), `scope` (ровно **3** канонических enum-значения: **`'default' | 'forum' | 'all_spaces'`**, единые в схеме `Platform`, `P8.1`, `Spec 09` и `ChatomSubjectErasureOrchestrator::ALLOWED_SCOPES`, Audit B5 #9!).
   - Ответ `data.result`: `authorized` (`bool`), `held` (`bool`), `authorization_id` (`?string`), `request_id`, `subject_user_id`, `scope` (`'default' | 'forum' | 'all_spaces'`), `expires_at` (ISO-8601 UTC), `holds` (массив активных судебных/модерационных/архивных hold `{hold_id, reason, space_id?, expires_at?}`), `denial_reason` (`?string`).
   - `platform.transcript_cleanup.authorize` **НЕ используется** для subject erasure!
2. **Строгое разделение авторизации и исполнения (`Audit B3 #5`, единый статус `held`):**
   - **`PlatformSubjectErasureAuthorizer::authorize(string $requestId, string $subjectUserId, string $scopeKind = 'all_spaces'): SubjectErasureAuthorizationDecision`** (эталон: [community_chatom_plugin_and_sockit_driver.php](../examples/php/community_chatom_plugin_and_sockit_driver.php)):
     - Выполняется строго вне SQL-транзакции (`S13`), проверяет допустимость `$scopeKind ∈ ['default', 'forum', 'all_spaces']`, вызывает `platform.subject_erasure.authorize`, сверяет `scope` в ответе и возвращает **`SubjectErasureAuthorizationDecision(authorized:, held:, reason:, authorizationId:, holds:)`**.
     - **НИКОГДА** не конструирует `ErasurePortResult(success: true)` самостоятельно и не рапортует завершённое стирание при `spaces_scanned = 0`!
   - **`ChatomSubjectErasureOrchestrator::eraseSubject(string $tenantId, string $requestId, string $subjectUserId, string $scopeKind = 'all_spaces'): ErasurePortResult`:**
     - **Шаг 1 (Валидация 3-значного `scope`, owner-допуск и fail-closed на `held`):** отображает `$scopeKind` в точный список разрешённых пространств **`$expectedSpaces`** (`'all_spaces' => ['default', 'forum']`, `'default' => ['default']`, `'forum' => ['forum']`; любое иное значение → `erasure_invalid_scope`), затем вызывает `$decision = $this->authorizer->authorize(...)`. Если `$decision->authorized === false` — возвращает fail-closed `ErasurePortResult(implemented: true, success: false, counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0], failureReason: $decision->reason ?? 'subject_erasure_denied')`. Если **`$decision->held === true`** — немедленно возвращает fail-closed:
       ```php
       new ErasurePortResult(
           implemented: true,
           success: false,
           counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => max(1, count($decision->holds))],
           failureReason: 'legal_hold_active',
       )
       ```
       *(КРИТИЧНО: использовать точные поля конструктора `implemented:`, `success:`, `counts:`, `failureReason:` — аргумента `succeeded:` НЕ существует!)*
     - **Шаг 2 (Fail-closed точное равенство множеств `missing` И `out-of-scope` ДО первого purge + физический purge и tombstones, `Audit B4 #20; Audit B5 #1 P0`):**
       - `ChatomSubjectErasureOrchestrator` объявляет **`public const array REQUIRED_SPACES = ['default', 'forum'];`** и **`public const array ALLOWED_SCOPES = ['default', 'forum', 'all_spaces'];`**, вычисляет точный **`$expectedSpaces`** для авторизованного `$scopeKind` и проверяет результат `TenantSpaceErasureDriver::listTenantSpaces($tenantId, $scopeKind)` по ОБЕИМ сторонам **СТРОГО ДО первого вызова `purgeSubjectInSpace()`**:
         1. **Пропуск обязательных spaces (`array_diff($expectedSpaces, $enumeratedSpaceKeys) !== []` или пустой список):** немедленно fail-closed с **0** вызовами `purgeSubjectInSpace()` и **0** квитанциями:
            `new ErasurePortResult(implemented: true, success: false, counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0], failureReason: 'erasure_required_spaces_missing')`!
         2. **Лишние / вне-scope spaces (`array_diff($enumeratedSpaceKeys, $expectedSpaces) !== []`, например драйвер вернул `['default', 'forum']` при авторизации только `'default'`, P0 `Audit B5 #1`):** немедленно fail-closed **ДО первого деструктивного вызова `purgeSubjectInSpace()`** с **0** вызовами purge и **0** квитанциями:
            `new ErasurePortResult(implemented: true, success: false, counts: ['spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0], failureReason: 'erasure_out_of_scope_spaces')`!
       - Итерирует **СТРОГО по `$expectedSpaces`** (никогда по невалидированному списку драйвера!), выбирает сообщения субъекта батчами и вызывает Chatom purge pipeline + зарегистрированный `EdufyMessagePurgeMember implements MessagePurgeMemberV2`:
         - `blocksPurge()` возвращает `true` при активном moderation/legal hold (сообщение пропускается и засчитывается в `counts['held']`, без тихого удаления!);
         - для допущенных сообщений физически стираются первичные сообщения, записываются tombstones (`tombstones_written`), очищаются `edufy.file-ref` ссылки/проекции и пользовательские `chatom_message_hides` субъекта (`counts['messages_purged']`).
     - **Шаг 3 (Долговечная квитанция `ErasureReceiptStore` СТРОГО ДО возврата `success: true`, `Audit B4 #20`):**
       - При `held > 0` возвращается fail-closed `ErasurePortResult(implemented: true, success: false, counts: ['spaces_scanned' => $spacesScanned, 'messages_purged' => $messagesPurged, 'tombstones_written' => $tombstonesWritten, 'held' => $held], failureReason: 'legal_hold_active')` (квитанция завершения НЕ записывается!).
       - При `held === 0` оркестратор **ДО возврата `success: true`** обязан сохранить идемпотентную долговечную квитанцию через внедрённый **`ErasureReceiptStore::record(ErasureCompletionReceipt)`** в таблицу `msg_erasure_receipts (request_id UNIQUE, tenant_id, authorization_id, subject_user_id, scope_kind, spaces_scanned, messages_purged, tombstones_written, completed_at)`, и **ТОЛЬКО ПОСЛЕ успешной фиксации квитанции** вернуть:
       ```php
       new ErasurePortResult(
           implemented: true,
           success: true,
           counts: ['spaces_scanned' => $spacesScanned, 'messages_purged' => $messagesPurged, 'tombstones_written' => $tombstonesWritten, 'held' => 0],
           failureReason: null,
       )
       ```

---

## 3. `laravel/reverb`, выравнивание с `DefaultChannelNamer` и долговечная доставка `Notifications → Community` (`P8.2`, `Audit B2 #30, #31`)

### 3.1 Конфигурация Broadcasting & Reverb и авторизация каналов по `DefaultChannelNamer` (`Audit B2 #30`)
1. Создаются отсутствующие файлы конфигурации **`apps/community/config/broadcasting.php`** (`default => env('BROADCAST_CONNECTION', 'reverb')`, connection `reverb` с `app_id`, `key`, `secret`, `options.{host,port,scheme}`) и **`apps/community/config/reverb.php`** (Redis scaling `REVERB_SCALING_ENABLED=true`).
2. В `tools/bin/compose-prod` заглушка `exit 78` для `community-realtime` заменяется на:
   ```yaml
   command: ["php", "artisan", "reverb:start", "--host=0.0.0.0", "--port=8081", "--no-interaction"]
   ```
   с healthcheck, `read_only: true`, `cap_drop: [ALL]` и регенерацией обоих `compose.prod.yaml` (`--write`) и `compose.prod.files.yaml` (`--write --files`).
3. **Владение signing secret и точное выравнивание имён каналов с `Chatom\Realtime\Internal\DefaultChannelNamer` (`B2 #30`):**
   - **Единственный владелец `REVERB_APP_SECRET` — `apps/community`!** BFF-сервисы (`apps/student`, `apps/admin`) **НЕ** имеют доступа к секрету Reverb и не подписывают каналы самостоятельно!
   - `Chatom\Realtime\Internal\DefaultChannelNamer` (и JS-клиент Chatom Echo) публикует и подписывается строго на следующие замороженные имена (с `DefaultChannelNamer::segment()` для экранирования сегментов вне `^[A-Za-z0-9_:@-]+$`):
     1. **`chatom.tenant.{tenant}.chatom.channel.{id}`** — канал default space внутри тенанта (для private/presence в Reverb с префиксом `private-` / `presence-` поверх этого имени);
     2. **`chatom.tenant.{tenant}.chatom.space.{space}.channel.{id}`** — канал именованного space (например, `forum`);
     3. **`chatom.tenant.{tenant}.chatom.user.{type}:{id}`** — персональный канал актора Chatom;
     4. **`private-edufy.alerts.{tenant}.{user}`** — канал кросс-сервисных алертов Edufy (`Notifications → Community`, биллинг/тарифы/CRM).
   - Владелец `community` публикует операцию **`community.realtime.authorize_channel`** (`POST /internal/v1/realtime/authorize-channel`, `kind: "query"`):
     - Принимает `socket_id`, `channel_name`, `actor_credential` (audience `'community'`).
     - Валидирует актора (`identity.principals.validate`), разбирает `channel_name` через общий парсер, согласованный с **`DefaultChannelNamer`** (строго проверяет совпадение `{tenant}` с активным тенантом актора, для `channel.{id}` / `space.{space}.channel.{id}` — реальное членство в `channel_members` нужного space, для `user.{type}:{id}` и `private-edufy.alerts.{tenant}.{user}` — строгое равенство актора).
     - При успехе вычисляет HMAC-SHA256 подпись по протоколу Pusher (`"{$socketId}:{$channelName}"` или `"{$socketId}:{$channelName}:{$channelDataJson}"` для presence) ключом `REVERB_APP_SECRET` и возвращает **`auth: "{$appKey}:{$hmacSignature}"`** (и `channel_data` для presence); при отказе возвращает `403 Forbidden`.
   - BFF (`apps/student` `POST /student-api/v1/realtime/auth`, `apps/admin` `POST /admin-api/v1/realtime/auth`) проксируют запрос строго в `community.realtime.authorize_channel`.
   - **Обязательные тесты `P8.2`:** реальная подписка Reverb + проверка формата Pusher auth `"{$appKey}:{$signature}"` для всех 4 шаблонов (`default` channel, `forum` space channel, `user` channel, `private-edufy.alerts.*`), а также cross-tenant-deny и non-member-deny!

### 3.2 Долговечная доставка `Notifications → Community → Reverb` с защитой от падения на ОБЕИХ сторонах (`Audit B2 #31`)
Полагаться на один in-process `afterCommit()` в `Notifications` и на неатомарный publish в `Community` недопустимо — падение процесса после commit оставляет запись зависшей или теряет push после ACK!
1. **Сторона `Notifications` (`modules/notifications/Notifications`):**
   - `EventRoutingRegistry` и `NotificationsServiceProvider` регистрируют маршруты для всех 6 событий: `billing.balance.low` (v2), `billing.burn.threshold` (v2), `billing.invoice.issued`, `billing.overage.billed`, `commerce.order.paid`, `commerce.subscription.changed`.
   - Owner-local таблица **`ntf_realtime_delivery_intents`** `(id UUID PK, source_event_id VARCHAR(64) NOT NULL, recipient_user_id UUID NOT NULL, tenant_segment VARCHAR(128) NOT NULL, category VARCHAR(64) NOT NULL, payload JSONB NOT NULL, status VARCHAR(24) CHECK (status IN ('pending','leased','delivered','dead_letter')), lease_token UUID NULL, lease_until TIMESTAMPTZ NULL, attempts INT NOT NULL DEFAULT 0, next_retry_at TIMESTAMPTZ NOT NULL, UNIQUE (source_event_id, recipient_user_id))`.
   - Внутри транзакции обработки события `Notifications` лишь вставляет `pending` intent и делает `COMMIT` + ACK входящего события.
   - **Обязательный долговечный sweeper-воркер (`notifications:realtime:sweep`):** регулярно сканирует `pending` (и протухшие `leased` с `lease_until < now()`) записи `ntf_realtime_delivery_intents` батчами с `FOR UPDATE SKIP LOCKED`, захватывает lease, вне SQL-транзакции вызывает `community.realtime.publish_alert` (ref-only payload `<= 8192` байт, детерминированный `CallContext::$operationId`, стабильный `source_event_id`), переводит запись в `delivered` или планирует exponential backoff retry (независимо от того, сработал ли in-process `afterCommit()`!).
2. **Сторона `Community` (`community.realtime.publish_alert`, `Audit B3 #17`):**
   - В транзакции Wire-команды **ДО возврата 200 ACK** `Community` сохраняет долговечную запись в **`msg_realtime_publish_intents`** `(delivery_intent_id UUID PRIMARY KEY, source_event_id VARCHAR(64) NOT NULL, recipient_id UUID NOT NULL, channel_name VARCHAR(255) NOT NULL, payload JSONB NOT NULL, status VARCHAR(24) CHECK (status IN ('pending','leased','published')), lease_token UUID NULL, lease_until TIMESTAMPTZ NULL, attempts INT NOT NULL DEFAULT 0, next_retry_at TIMESTAMPTZ NOT NULL, UNIQUE (source_event_id, recipient_id))`!
   - **ЗАПРЕЩЕНО** использовать `UNIQUE (source_event_id)` в одиночку — одно биллинговое событие доставляется нескольким получателям, поэтому дедупликация выполняется строго по **`delivery_intent_id UUID PRIMARY KEY`** И **`UNIQUE (source_event_id, recipient_id)`**!
   - Идемпотентный publish-воркер `Community` (`community:realtime:dispatch-alerts`) отправляет `pending`-интенты в `Reverb` и отмечает `published`, повторяя при временной недоступности `Reverb` без потери события и без дублирования!
3. **Обязательные тесты `P8.2`:**
   - **Multi-recipient delivery + replay (`Audit B3 #17`):** 1 биллинговое событие доставляется **2 различным получателям** → оба получают свой realtime-алерт (2 строки в `msg_realtime_publish_intents`), а повторная доставка любого `delivery_intent_id` / `(source_event_id, recipient_id)` идемпотентна (0 дубликатов)!
   - Симуляция падения процесса (а) в `Notifications` после `COMMIT` intent (sweeper подхватывает и доставляет!) и (б) в `Community` после ACK `publish_alert`, но до ответа Reverb (dispatcher доставляет и дедуплицирует по `(source_event_id, recipient_id)`!).

---

## 4. Интеграция `SocKit` в `modules/community/Social`, 7 поверхностей `PrivacyFloor` и мост в `Messenger` (`P8.3`, `Audit B2 #29, #32–#34; Audit B3 #2, #18`)

### 4.1 Пакеты, единая каноническая команда `sockit:make-panel` и `config/sockit.php` (`Audit B2 #32; Audit B3 #18`)
- В `apps/community`: `axiomasoft/sockit`, `sockit-posts`, `sockit-groups`, `sockit-reactions` (SHA после `P4.5`, включая `Posts::readMany` с каноническим скалярным ключом `"{$ref->panel->value}:{$ref->kind->value}:{$ref->id}"` и O(1) batch SQL roundtrips!).
- **`apps/community/config/sockit.php`** (эталон: [examples/config/sockit.edufy.php](../examples/config/sockit.edufy.php)): `storage.deployments` ОБЯЗАН регистрировать деплоймент **`'community'`** (и совместимый `'pgsql'` с тем же `cluster` и `endpoint` для `StorageDeployment::assertConsistent()`), строго с ключами `['cluster' => ..., 'endpoint' => ['host' => ..., 'port' => ...], 'aliases' => []]`; в `apps/community/config/database.php` зарегистрировано PostgreSQL-соединение `'community'` (`search_path => 'community'`), совпадающее с `--connection=community`.
- **Единая каноническая команда генерации панели (идентична в `Spec 09` и `P8.3`, с точными manifest IDs `sockit.posts,sockit.groups` из `PostsModule.php:17`/`GroupsModule.php:17` и БЕЗ несуществующего флага `--admission-guard`!):**
  ```bash
  php apps/community/artisan sockit:make-panel EdufySocial \
    --id=edufy.social \
    --host=school \
    --modules=sockit.posts,sockit.groups \
    --prefix=soc_ \
    --connection=community \
    --schema=community
  php apps/community/artisan sockit:panel:migrations edufy.social
  ```
  Сгенерированная миграция переносится/оборачивается в consumer-owned миграцию модуля `Social` с явным вызовом `Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute')` и 4-факторным run-bound `down()` guard (`OwnerAdmission` + `EDUFY_DB_DISPOSABLE === '1'` + `current_database() === 'edufy_clean_' . $runId` + PG comment `shobj_description(oid, 'pg_database') === 'edufy-test-run:' . $runId`, Audit B3 #7; при `packman.schema.auto_load_migrations = false`!); в `apps/community/service.json` `processes` остаётся объектом с настройками `worker.queues`.

### 4.2 Все 7 поверхностей `PrivacyFloor` (`EdufySurfaceKindMap`), `sockit.events.deliver` и реальный fail-closed `EdufySocKitRoleAuthorizer` (`Audit B2 #29; Audit B3 #2; Audit B4 #2, #3`)
`SocKit\Surfaces\Data\SurfaceKindId` требует dotted-идентификатор без подчёркиваний (`~^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$~D`). Поэтому `EdufySocialSurfaceProvider` регистрирует 7 валидных dotted `SurfaceKindId`, а общий класс **`Social\Infrastructure\SocKit\EdufySurfaceKindMap`** (`TO_PRIVACY_FLOOR`) отображает их 1:1 в ключи канонического `modules/community/Social/config/social.php` (**используется ОДИНАКОВО в `EdufySocKitRoleAuthorizer` И `TariffGatedActionAuthorizer`; НИКАКОГО добавления `'group'` в `class_community` и `school_community`!**):

| SocKit `SurfaceKindId` (валидный dotted ID) | Ключ `social.php` (`EdufySurfaceKindMap::TO_PRIVACY_FLOOR`) | `allowed_scopes` | `default_scope` | `max_scope` | `minor_max_scope` | `minor_default_scope` | `contour_levels` |
|---|---|---|---|---|---|---|---|
| `edufy.tenant-default` | `tenant_default` | `['contour', 'group', 'direct']` | `'contour'` | `'contour'` | `'contour'` | `'contour'` | `['class', 'school']` |
| `edufy.class-community` | `class_community` | **`['contour', 'direct']`** | `'contour'` | `'contour'` | `'contour'` | `'contour'` | `['class']` |
| `edufy.school-community` | `school_community` | **`['contour', 'direct']`** | `'contour'` | `'contour'` | `'contour'` | `'contour'` | `['school']` |
| `edufy.club` | `club` | `['group', 'direct']` | `'group'` | `'group'` | `'group'` | `'group'` | `[]` |
| `edufy.subject` | `subject` | `['group', 'direct']` | `'group'` | `'group'` | `'group'` | `'group'` | `[]` |
| `edufy.school-public` | `school_public` | `['public']` | `'public'` | `'public'` | **`'direct'`** | **`'direct'`** | `[]` |
| `edufy.platform-announcements` | `platform_announcements` | `['platform', 'public']` | `'platform'` | `'public'` | **`'direct'`** | **`'direct'`** | `[]` |

- **Реальный fail-closed `EdufySocKitRoleAuthorizer::decide(ActionRequest): AuthorizationDecision` (`Audit B3 #2; Audit B4 #2, #3`):**
  - **КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО** оставлять безусловную заглушку `return AuthorizationDecision::allow(...)`!
  - `EdufySocKitRoleAuthorizer::decide()` обязан на каждом вызове (включая реальный read path `PostStore::admitted()` → `requireAllowed()` и outbox relay `OutboxRelay::guard()`) fail-closed проверять:
    1. Отображение `$request->surface->kind` через **`EdufySurfaceKindMap::privacyFloorKey($request->surface->kind)`** в точную 7-строчную матрицу `social.php` (неизвестная поверхность → **`deny('privacy.unknown_surface')`**);
    2. Аутентификацию актора и запрет `ai_agent` (`S19`);
    3. **Доставка outbox-релея (`'sockit.events.deliver'`, `OutboxRelay.php:164-168` + `ActorContexts::forWorker()`, `Audit B4 #3`):** действие `'sockit.events.deliver'` допускается **СТРОГО** когда актор — доверенный воркер релея с **`$request->actor->provenance === ContextProvenance::Worker`** И **`$request->actor->kind ∈ {ActorKind::Service, ActorKind::System}`** (в рамках целевой школы для `host->type === 'school'`; `sockit.relay.handles` в `SocialServiceProvider` формирует `OperationHandle` именно от имени системного/сервисного актора релея); для любого обычного пользователя (`ActorKind::Person`) или не-воркерного provenance (`Http`/`Direct`) возвращается fail-closed **`deny('roles.worker_delivery_required')`**!
    4. Принадлежность актора целевой школе и целевому контуру + совпадение `contour_levels` (чужая школа или чужой контур → **`deny`**!);
    5. Все ограничения `PrivacyFloor`: `allowed_scopes`, `max_scope`, `minor_max_scope`, `minor_default_scope` (включая безусловный **`deny` для несовершеннолетнего** на `edufy.school-public` и `edufy.platform-announcements` и отказ `'group'` на `edufy.class-community`/`edufy.school-community`!);
    6. Наличие валидной роли актора строго по **реальным upstream `commandType()` / `ActionRequest` именам `SocKit`** (`Audit B5 #11` — ZERO вымышленных имён вроде `'reactions.toggle'`, `'posts.reply'` или `'posts.moderate'`!):
       - **Read (`MEMBER_ROLES`):** `posts.read`, `groups.read`, `reactions.read`, `reactions.counts`, `reactions.summary`, `sockit.surfaces.get`;
       - **Write (`MEMBER_ROLES`, а на `edufy.school-public` — `MODERATION_ROLES`, на `edufy.platform-announcements` — `platform_admin`):** `posts.create`, `posts.edit`, **`posts.publish`**, `posts.delete`, `posts.audience`, **`reactions.add`**, **`reactions.remove`**, `groups.join`, `groups.leave`;
       - **Group-admin (`GROUP_ADMIN_ROLES`: `teacher`, `curator`, `moderator`, `school_admin`, `school_director`, `platform_admin`):** `groups.create`, `groups.policy`, `groups.approve`, `groups.invite`, `groups.add_member`, `groups.remove_member`;
       - **Moderation / surface-admin (`MODERATION_ROLES`: `moderator`, `school_admin`, `school_director`, `platform_admin`):** `posts.hold`, `posts.reject`, `posts.hide`, `posts.restore`, `reactions.rebuild`, `sockit.surfaces.create`, `sockit.surfaces.archive`, `sockit.surfaces.resume`, `sockit.surfaces.delete`;
       - **Outbox relay worker (строго `ContextProvenance::Worker` + `ActorKind::Service|System`):** `sockit.events.deliver`;
       - Любое неизвестное действие (включая вымышленное `'reactions.toggle'`) или отсутствие роли → fail-closed **`deny('roles.unknown_action_denied')`**!
- **Сохранение двойной проверки в `PublicPostsHandlers` (`Audit B #44`):**
  - Перевод гидратации на `Posts::readMany()` (из `P4.5`) **НЕ снимает** существующую фильтрацию в `PublicPostsHandlers::read()`:
    1. Пересечение запрошенных `$refs` с `PostMeta::where('school_id', $school)->whereIn('sockit_post_ref', $refs)`.
    2. Проверка `$this->social->publicPostRefs(...)` (действительно ли пост остаётся публично промоутированным и не скрытым).
    3. Только затем батч-гидратация через `SocKitSocialDriver::hydrate()` → `Posts::readMany($handle, $refs)` с проверкой viewer visibility.
  - **Обязательные production-container denial и allow тесты в `P8.3` и `P8.4` (`Audit B3 #2; Audit B4 #2, #3`):** резолвить `SocKit\Audience\Contracts\ActionAuthorizer::class` из реального production-контейнера `apps/community` и доказать: (а) все 7 ключей `EdufySurfaceKindMap::TO_PRIVACY_FLOOR` конструируют валидные `SurfaceKindId` и выбирают свой `PrivacyFloor`; (б) `allow` для взрослого и валидного ученика в своём классе на `edufy.class-community`; (в) `allow` для воркера релея (`ContextProvenance::Worker` + `ActorKind::Service|System`) на `'sockit.events.deliver'` и **`deny`** для обычного пользователя (`ActorKind::Person`) на `'sockit.events.deliver'`; (г) `deny` для **несовершеннолетнего** на `edufy.school-public` и `edufy.platform-announcements` (а также всех 7 поверхностей `social.php` с отказом `'group'` в `edufy.class-community`/`edufy.school-community`), (д) `deny` для **чужого контура / чужой школы**; плюс скрытие поста, отзыв промоушена и чтение комментариев в `chatom-forum` после отзыва видимости исходного поста!

### 4.3 `EdufySocKitMediaResolver` и единый контракт `BridgeEventIngestor` (`Audit B2 #33, #34`)
- **`EdufySocKitMediaResolver implements SocKit\Posts\Contracts\MediaResolver`** (эталон: [community_chatom_plugin_and_sockit_driver.php](../examples/php/community_chatom_plugin_and_sockit_driver.php), `B2 #34`):
  - Точная сигнатура: `associate(OperationHandle $handle, MediaReference $media): AuthorizationDecision`.
  - Вне SQL-транзакции извлекает проверенный школьный UUID (`$schoolUuid`) и audience-bound `actorCredential` (audience `'community'`) и вызывает `files.references.visibility` со **строго соответствующим `ReferenceVisibilityHandler.php:45-50` контекстом**:
    - `scope: ['type' => 'school', 'owner' => 'files', 'id' => $schoolUuid, 'purpose' => 'references.visibility']`
    - `actorCredential: $actorCredential`
    - `payload: ['actor_id' => $actorId, 'file_ids' => [$media->id]]`
  - Проверяет `data.result.grants[]` (`file_id === $media->id && visible === true`); при отсутствии школьного UUID или credential немедленно возвращает fail-closed `deny`.
  - Отдельно тестируются: ассоциация медиа при создании/редактировании поста И перепроверка видимости при чтении поста другим зрителем (`PostStore::view()`).
- **Реальное событие `SocKit` (`EventEnvelope`) и единственный канонический контракт моста в `Messenger` (`Audit B2 #33; Audit B5 #10`):**
  - `SocKit\Posts\Internal\PostMutation` формирует внутренний `MutationEvent(type: 'posts.published', refs: ['post' => $resource])`, который `SocKit\Operations\Internal\Envelope\Envelope` упаковывает в **`SocKit\Operations\Data\EventEnvelope`** со свойствами **`$event->eventType`** (`'posts.published'`) и **`$event->payload['post']`** (`SocKit\Support\Data\ResourceRef`) и передаёт в `OutboxConsumer::consume(EventEnvelope $event, ReplayMode $mode): DeliveryResult`.
  - `SocKitToMessengerOutboxConsumer` (в модуле `Social`, `implements SocKit\Operations\Contracts\OutboxConsumer`) проверяет **`$event->eventType === 'posts.published'`** и извлекает `ResourceRef` из **`$event->payload['post']`** (НИКОГДА несуществующие `$event->type` или `$event->refs['post']`!), загружает метаданные поста (`PostMeta`), отображает поверхность SocKit в канонический scope `BridgeInbox::KNOWN_SCOPES` (`class_community → 'contour:class'`, `school_community → 'contour:school'`, `club|subject → 'group'`, прочие → `'direct'` или явный `Skipped`), и **НЕ импортирует `Messenger\Application\Bridge\BridgeInbox` напрямую**!
  - **Единственный канонический PHP-контракт во всех спецификациях и карточках (`Spec 09`, `Spec 10`, `P8.3`):**
    **`Messenger\Contracts\Bridge\BridgeEventIngestor::ingest(BridgeEventEnvelope $envelope): BridgeIngestResult`** (биндится на `BridgeInbox` в `MessengerServiceProvider`)!
  - Сквозной тест `posts.published → Messenger\Contracts\Bridge\BridgeEventIngestor → Reverb` запускается в `P8.4` (после `P8.2` и `P8.3`).
  - Миграция `edufy_msg_bridge_events_widen_event_id.php` использует реальный `Messenger\Infrastructure\Composition\OwnerAdmission`; тестируются исторический 26-char ULID, живой 36-char UUIDv7, replay и статус `Skipped`.

---

## 5. Тарифное гейтирование Community без DI-цикла (`P8.4`, `Audit B2 #52`)

Эталон: `TariffGatedActionAuthorizer` в [examples/php/community_chatom_plugin_and_sockit_driver.php](../examples/php/community_chatom_plugin_and_sockit_driver.php).
1. **Разрыв цикла DI в конструкторе декоратора (`Audit B2 #52`):**
   - Базовый авторизатор ролей и 7 поверхностей `PrivacyFloor` реализуется конкретным классом **`Social\Infrastructure\SocKit\EdufySocKitRoleAuthorizer implements ActionAuthorizer`**.
   - Конструктор декоратора **`TariffGatedActionAuthorizer`** принимает **конкретный `EdufySocKitRoleAuthorizer $inner`** (а НЕ интерфейс `ActionAuthorizer`, который глобально связан с самим `TariffGatedActionAuthorizer`!) — либо используется явный contextual binding `$app->when(TariffGatedActionAuthorizer::class)->needs(ActionAuthorizer::class)->give(EdufySocKitRoleAuthorizer::class)`.
   - **Обязательные production-container тесты `P8.4` (`Audit B2 #52; Audit B3 #2`):** разрешить `ActionAuthorizer::class` из реального production DI-контейнера `apps/community` и проверить: (а) `deny` для несовершеннолетнего на `school_public` и `platform_announcements`, (б) `deny` для чужого контура / чужой школы, (в) `allow` для валидного ученика в своём классе, и (г) `groups.create` через `TariffGatedActionAuthorizer` (доказывая 0 циклов DI и реальное исполнение fail-closed `EdufySocKitRoleAuthorizer`!).
2. **Точные SocKit actions, `EdufySurfaceKindMap` и единый DTO (`Audit B #43; Audit B4 #2, #3; Audit B5 #11`):**
   - `TariffGatedActionAuthorizer::decide(ActionRequest $request): AuthorizationDecision` после `$this->inner->decide($request)` (который проверяет строго реальные upstream actions `SocKit`, отклоняя любые вымышленные имена вроде `'reactions.toggle'`) отображает `$request->surface->kind` через **`EdufySurfaceKindMap::privacyFloorKey($request->surface->kind)`** (неизвестная поверхность → fail-closed `deny('privacy.unknown_surface')`) и проверяет реальные имена действий SocKit:
     - `'groups.create'` (`GroupMutation::commandType()`) → `community.social:clubs_enabled`
     - `'groups.policy'` (`GroupMutation::commandType()`) → `community.social:clubs_enabled`
     - `'posts.create'` и **`'posts.publish'`** на поверхности `edufy.school-public` (floor key `'school_public'`) → `community.social:showcase_promote_enabled`
     - Любое неизвестное действие (включая вымышленные `posts.promote*` / `reactions.toggle`) → fail-closed `deny` (с **0** вызовами `Commerce`!).
     - `'sockit.events.deliver'` (разрешённый внутренним авторизатором строго для воркера релея) НЕ требует тарифного права и пропускается с **0** вызовами `Commerce`!
   - School/tenant извлекается из `$request->surface->host->value` / `$request->actor->installation->id`.
   - Читает `evaluated_attributes` из `commerce.entitlements.check_many` (кэш TTL `<= 30s` с ключом `(actor_id, school_id, surface_kind, feature_key)`).
   - При недоступности `apps/commerce` **платные коммерческие действия** (`groups.create`, `posts.create` на `edufy.school-public`, голосовые/опросы/AI-ассистент в `ValidateTariffEntitlementStage`) получают **fail-closed `deny`** (проверяется через настоящий `SocKit\Groups\Groups`!).
3. **Железные инварианты безопасности (`S17`, `S18`, `S19`):**
   - Никакой платный тариф **никогда не расширяет `PrivacyFloor`** (`minor_max_scope` и `minor_default_scope` всех 7 поверхностей) и не обходит `idt_consents`.
   - Чтение истории, скрытие, удаление, модерация и **кризисные обращения (`ai_crisis_events`)** работают на 100% при нулевом балансе и выключенном `apps/commerce`.
   - `ai_agent` жёстко отклонён `EdufySocKitActorResolver` (`S19`).
