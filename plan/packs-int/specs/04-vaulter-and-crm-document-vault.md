# Спецификация 04 — Апгрейд `Vaulter`, живой CAS и хранилище документов биллинга и школьной CRM

Эта спецификация задаёт полную архитектуру интеграции `axiomasoft/vaulter` (`vaulter-core`, `vaulter-media`, `vaulter-drive`, `vaulter-documents`) в сервис `apps/files` (owner-схема PostgreSQL `files`):
1. Апгрейд `vaulter` с пина `03dce04bbb5fd1c21e72454facc39f05723f3b63` до `20db86fb9ddd7aa5c764ac9e6d83339406020fdf` (+ upstream `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` и `php: >=8.4 <8.7`).
2. Строгое 3-слойное разделение конфигураций (`config/vaulter.php`, `config/vaulter-media.php`, `config/vaulter-drive.php`) с `ids.strategy = 'uuid7'`, `ids.host_keys = 'uuid'`, `tenancy.enabled = true`, `database.write_guard = true`, `vaulter-media.dedup.scope = 'tenant'`.
3. Живой CAS-поток (`ContentStore::stage()` → `ClamAvContentScanner` → `BlobStore::commitStaged()` → `BlobPins::pin()`/`unpin()`) с переводом `AcceptBytes`, `ServeReceipt`, `DownloadBytesController` и `SubjectFileTombstone` на единый порт `Files\Contracts\FileBytes` при 100% сохранении таблиц `att_*` и SQL-функции **K2** (`files.commit_binding_v1`).
4. Безопасная доставка зашифрованных документов (XChaCha20-Poly1305, `v_blobs.wrapped_dek`) через авторизованный дешифрующий stream-grant сервиса Files с единым полем ответа **`stream_url`**, так как `ContentDelivery::directUrl()` принудительно отказывает для зашифрованных блобов.
5. Симметричная блокировка `apply_legal_hold` vs `trash_node` / `purge_node` / `delete_drive` / `purge_drive_finish` / `delete_file_revision` по всем пяти `target_kind` (`drive`, `subtree`, `node`, `file`, `revision`) через единый SPI `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` и серверный расчёт обязательного срока хранения по **402-ФЗ ст. 29** (исключительная верхняя граница **`(reportingYear + minYears + 1)-01-01T00:00:00Z`** при `minYears >= 5` и предикате `clock_timestamp() < hold_until`).
6. Потабличная матрица `Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies` (без масок `v_*`!) с чётким разделением: **31 активная базовая таблица `v_*`** по умолчанию (`vaulter.modules.webhooks = false`) + 2 опциональные таблицы Webhooks (`v_webhook_endpoints`, `v_webhook_deliveries` = 33 известных базовых таблицы) + 43 таблицы спутников = **74 активных таблицы `v_*`** (**76 известных таблиц** во всех 5 репозиториях).
7. **7 `ContractCatalog`-валидных операций документного хранилища** (`files.documents.uploads.init`, `files.documents.store_immutable`, `files.documents.issue_read_grant`, `files.documents.apply_legal_hold`, `files.documents.verify_integrity`, `files.drive.nodes.list`, `files.crm_vault.ensure_folder`) + выделенная 8-я операция **`files.commerce_assets.issue_read_grant`** для Commerz Marketplace, с выносом staging и ClamAV за пределы транзакции `PostgresIdempotencyRegistry::runCommand()` и немедленным pre-TX replay сохранённого исхода до проверки `v_upload_sessions.expires_at`.

Интеграция 4 спутниковых репозиториев (`vaulter-ai`, `vaulter-collaboration`, `vaulter-editor-pro`, `vaulter-sheets`) и их 43 таблиц описана в [Спецификации 11](./11-vaulter-satellites-ai-collab-editor-sheets.md).

---

## 1. Апгрейд `vaulter` (`03dce04b` → `20db86fb9` + upstream PR) и порядок раскатки P3.2 → P3.3

### 1.1 Breaking changes и целевая схема подключения
1. **Переименование пакетов Composer:**
   - `axioma-studio/vaulter-core` → **`axiomasoft/vaulter-core`**
   - `axioma-studio/vaulter-media` → **`axiomasoft/vaulter-media`**
   - Добавляемые пакеты в `modules/files/Files/composer.json` (транзитивно подтягиваются генератором `tools/bin/new-service` в `apps/files/composer.json` и `bootstrap/providers.php` — ручное редактирование `bootstrap/providers.php` и `architecture/manifests/modules.json` запрещено; разрешение новых зависимостей и обновление `composer.lock` выполняется явной целевой командой `composer --working-dir=apps/files update axiomasoft/vaulter-core axiomasoft/vaulter-media axiomasoft/vaulter-drive axiomasoft/vaulter-documents axiomasoft/packman axiomasoft/packman-plugins axiomasoft/packman-schema --with-all-dependencies --no-interaction` + чистый `composer --working-dir=apps/files install --no-interaction --no-dev` — НИКОГДА `composer update --lock`!):
     - `axiomasoft/vaulter-drive`
     - `axiomasoft/vaulter-documents` (для спутников из Спецификации 11)
     - `axiomasoft/packman:^0.1.2`, `axiomasoft/packman-plugins:^0.1.2`, `axiomasoft/packman-schema:^0.1.2`.
   - Обновить `url` в `architecture/manifests/private-packages.json`: `https://github.com/axioma-studio/vaulter.git` → `https://github.com/axiomasoft/vaulter.git`.
2. **Удаление `Vaulter\Media\Configuration\MediaConfig`:**
   - Текущие `modules/files/Files/src/FilesServiceProvider.php:45-60` и `modules/files/Files/tests/Unit/VaulterFileCustodyTest.php:19` используют удалённый `MediaConfig` и вручную конструируют `#[Internal]` классы `FlysystemStorageDriver` и `Sha256ContentStore`.
   - Целевая чистая схема:
     - В `apps/files/config/packman.php` зафиксировано `'schema' => ['auto_load_migrations' => false]` — `Vaulter\Modules\ModuleApplier::schema()` (`packages/core/src/Modules/ModuleApplier.php:149`) проверяет этот флаг и НЕ регистрирует пакетные миграции в обход owner-обёртки `Files`.
     - В `VaulterFileCustody` инжектируются **только публичные контракты** `Vaulter\Media\Contracts\Cas\ContentStore`, `Vaulter\Media\Contracts\Cas\BlobStore`, `Vaulter\Media\Contracts\Cas\BlobPins` и `Vaulter\Media\Configuration\MediaOptions`, а НЕ `#[Internal]` реализации.
3. **Устранение циклической зависимости между P3.2 и P3.3:**
   - **До** первого живого CAS-вызова в **P3.2** разворачивается минимальный owner-фундамент в `apps/files`:
     1. Разделённые конфиги `config/vaulter.php` (`ids.strategy = 'uuid7'`, `ids.host_keys = 'uuid'`, `tenancy.enabled = true`, `database.write_guard = true`), `config/vaulter-media.php` (`dedup.scope = 'tenant'`), плюс хостовый `config/files.php` с `files.vaulter.edufy_platform_tenant_uuid`.
     2. Owner-миграция ядра **Core + Media** (6 таблиц: `v_outbox`, `v_outbox_consumers`, `v_outbox_deliveries`, `v_idempotency_keys`, `v_blobs`, `v_blob_references`) в схеме `files` с регистрацией в `architecture/manifests/data-ownership.json` (проходит `db verify` V1/V2/V3/V6!).
     3. Container SPI bindings в `FilesServiceProvider`: `EdufyVaulterTenantResolver` (`TenantResolver` + `ResolvesOwnerTenant`), `EdufyKeyManagementPort` (`KeyManagementPort`), `ClamAvContentScanner` / `DeterministicTestScanner` (`ContentScanner`).
   - Затем **P3.3** добавляет owner-миграцию **Drive + Documents** (18 + 7 = 25 таблиц, итого **31 активная базовая таблица `v_*`**!) + `att_legal_holds` + `att_document_stream_grants`, `config/vaulter-drive.php`, `config/vaulter-documents.php`, три `ProfileProvider`, `EdufyLegalHoldDeletionGuard`, `S3DirectContentUrlSigner` и полный `TenantSqlCarrierPolicies`.
   - Приёмка P3.2 обязательно выполняется на **пустой** owner-БД `files` с `packman.schema.auto_load_migrations = false`.

### 1.2 Криптография и антивирус (152-ФЗ и fail-closed защита)
- **Сегментированное шифрование XChaCha20-Poly1305 (`ext-sodium`):**
  - В `FilesServiceProvider` привязывается `Vaulter\Media\Encryption\KeyManagementPort` → `Files\Infrastructure\Vaulter\EdufyKeyManagementPort` (KEK загружается из `FileSecrets` с поддержкой ротации по `key_id`; исторические `key_id` сохраняются для `unwrap()`!).
  - Exact SPI (`packages/media/src/Encryption/KeyManagementPort.php`):
    - `wrap(#[SensitiveParameter] string $dek): array` — возвращает `['key_id' => int|string, 'wrapped_dek' => string]` (бинарный KMS envelope).
    - `unwrap(int|string $keyId, string $wrappedDek): string`.
  - При активной привязке `KeyManagementPort` каждый новый CAS-объект шифруется `SegmentedSecretStreamCipher`, а в `v_blobs` заполняются `encryption_key_id` и `wrapped_dek`. Чтение идёт потоково через `EncryptedReadStream` / `BlobStore::read()`.
- **Антивирус `Vaulter\Media\Content\ClamAvContentScanner` (`packages/media/src/Content/ClamAvContentScanner.php`):**
  - Минимальная версия демона `clamd` — **`1.5.5`** (`ClamAvContentScanner::MIN_VERSION = '1.5.5'`, проверяется через `zVERSION\0` перед `zINSTREAM\0`!). При версии `< 1.5.5` или недоступном сокете возвращается `ScanResult(ScanVerdict::Failed, 'scanner_unavailable')`.
  - В `production` привязывается исключительно `ClamAvContentScanner` (Unix-сокет `unix:///run/clamav/clamd.ctl` или приватный `tcp://clamav:3310`); в `testing`/`local` допускается `DeterministicTestScanner` (реагирует на EICAR-сигнатуру как `ScanVerdict::Infected`, на маркер недоступности — `ScanVerdict::Failed('scanner_unavailable')`), с жёстким boot guard'ом, запрещающим тестовый сканер в `production`.
  - Политика при сбое сканера — строго **fail-closed**: при `ScanVerdict::Infected` или `ScanVerdict::Failed` (включая `scanner_unavailable`, `scanner_timeout`, `content_identity_mismatch`, `too_large`) объект **отклоняется**, временный `StagedObject::discard()` немедленно удаляется, и файл НЕ становится доступным ни для скачивания, ни для `files.attachments.prepare` / K2.

---

## 2. Строгое 3-слойное разделение конфигураций Vaulter

Конфигурации Core, Media и Drive **НИКОГДА не смешиваются** в один файл. Каждому пакету соответствует собственный файл в `apps/files/config/`, проверяемый против upstream `Options` (с `ConfigurationValidator::rejectUnknownKeys()`) на старте приложения:

| Файл конфигурации | Эталон в плане | Ключевые обязательные параметры |
|---|---|---|
| `apps/files/config/vaulter.php` | [vaulter.edufy.php](../examples/config/vaulter.edufy.php) | Строго 11 корневых ключей `VaulterOptions`: `database.connection = 'pgsql'`, `database.table_prefix = 'v_'`, `database.write_guard = true`, `ids.strategy = 'uuid7'`, `ids.host_keys = 'uuid'`, `tenancy.enabled = true`, `tenancy.resolver = EdufyVaulterTenantResolver::class`, `tenancy.rls = true`, `modules.webhooks = false` |
| `apps/files/config/vaulter-media.php` | [vaulter-media.edufy.php](../examples/config/vaulter-media.edufy.php) | `disk = 'files_cas'`, `dedup.scope = 'tenant'` (кросс-тенантная дедупликация невозможна), `gc.grace_hours = 24`, `gc.orphan_grace_hours = 24`, `content_store`, `storage_driver`, `blob_store` |
| `apps/files/config/vaulter-drive.php` | [vaulter-drive.edufy.php](../examples/config/vaulter-drive.edufy.php) | `profiles.default`, `profiles.providers` (только подклассы `ProfileProvider`), `scan.*`, `access.permission_drivers`, `downloads.delivery_mode = 'strict'`, `downloads.direct_ttl_seconds = 300`, `uploads.*`, `trash.retention_days = 30`, `schedule.*` |

**Host SPI, привязываемые в контейнере (`FilesServiceProvider`, НЕ в произвольных массивах конфига):**
1. `Vaulter\Contracts\Tenancy\TenantResolver` + `Vaulter\Contracts\Tenancy\ResolvesOwnerTenant` → `EdufyVaulterTenantResolver`
2. `Vaulter\Media\Encryption\KeyManagementPort` → `EdufyKeyManagementPort`
3. `Vaulter\Media\Contracts\Cas\ContentScanner` → `ClamAvContentScanner` (prod) / `DeterministicTestScanner` (non-prod)
4. `Vaulter\Media\Contracts\Cas\DirectContentUrlSigner` → `S3DirectContentUrlSigner` (только для незашифрованных блобов!)
5. **`Vaulter\Drive\Contracts\Security\NodeDeletionGuard`** → `EdufyLegalHoldDeletionGuard`

**Обязательный boot-тест верификации:** резолвит `VaulterOptions`, `DatabaseOptions`, `IdsOptions`, `TenancyOptions`, `MediaOptions`, `DriveOptions`, `ProfileRegistry` и контейнерные SPI, затем сверяет `information_schema.columns` в PostgreSQL (подтверждая `data_type = 'uuid'` у `v_drives.id`, `v_drives.tenant_id`, `v_drives.owner_id`, `v_nodes.id`, `v_blobs.id`, `v_blobs.tenant_id`), отсутствие необъявленных таблиц для активного профиля (**31 базовая `v_*`** без Webhooks) и запрет кросс-тенантного чтения.

---

## 3. Точный CAS SPI поток, порт `Files\Contracts\FileBytes` и сохранение K2

### 3.1 Контракт CAS (`Vaulter\Media\Contracts\Cas\*`) и порядок блокировок
В `vaulter-media` метод `stage()` принадлежит **`ContentStore`**, а НЕ `BlobStore`:

1. **Вне транзакции БД (фаза I/O и сканирования):**
   - `$staged = $contentStore->stage($stream);` → `StagedObject` (`path()`, `sha256()`, `sizeBytes()`, `readStream()`, `discard()`).
   - Сверка серверно вычисленного `$staged->sha256() === $expectedSha256`.
   - Сканирование `$scanner->scan(new ScanInput(stream: $staged->readStream(), size: $staged->sizeBytes(), ...))` → при любом вердикте кроме `ScanVerdict::Clean`: `$staged->discard()` и fail-closed отказ!
   - Фиксация объекта в CAS-хранилище: `$snapshot = $blobStore->commitStaged($staged, BlobScope::tenant($tenantUuid), $disk);` (шифрование DEK через `KeyManagementPort`, запись байтов на `files_cas`, создание/нахождение строки `v_blobs` в рамках `tenant:<uuid>`).
   - В блоке `finally` вызывается `$staged->discard()` для гарантии очистки временного файла.
2. **Внутри той же `VaulterDatabase` транзакции, что и мутация owner-записи (строгий порядок блокировок: `owner → blob`):**
   - Привязка пина: `$blobPins->pin($snapshot, $ownerType, $referenceKey)` (для `att_files`: `$ownerType = 'att_file'`, `$referenceKey = $fileId`; для Vaulter Drive: `$ownerType = 'file_revision'`, `$referenceKey = $revisionId`).
   - Снятие пина при удалении/стирании: `$blobPins->unpin($blobId, $ownerType, $referenceKey)` в той же транзакции, где удаляется/помечается owner-строка.
   - При конкурентном GC и получении `BlobUnavailableException` между `commitStaged()` и `pin()` выполняется ограниченная пере-фиксация (до 2 попыток ре-стейджинга из исходного потока или пере-коммита до начала SQL-транзакции); если транзакция откатилась после `commitStaged()`, unpinned-объект безопасно подбирается `vaulter:blobs:gc` по истечении `vaulter-media.gc.orphan_grace_hours` (`24h`).

### 3.2 Миграция слоёв `modules/files/Files` без нарушения Deptrac и K2
Слой `Application` модуля `Files` работает **исключительно** через собственный порт **`Files\Contracts\FileBytes`** (`modules/files/Files/src/Contracts/FileBytes.php`) и расширенный порт `Files\Contracts\BlobCustody` (реализуется `Files\Infrastructure\Vaulter\VaulterFileCustody`):

| Класс Edufy (точные пути!) | Изменение при переводе на Vaulter CAS |
|---|---|
| `modules/files/Files/src/Contracts/FileBytes.php` | Сохраняется обратная совместимость `put/get/delete/exists`; добавляется CAS-порт `Files\Contracts\BlobCustody` (`stageAndCommit`, `readStream`, `pinInTransaction`, `unpinInTransaction`) |
| `modules/files/Files/src/Application/Uploads/AcceptBytes.php` | Сохраняет запрет ambient TX (`DB::transactionLevel() !== 0`). Вызывает `BlobCustody::stageAndCommit()` (с проверкой SHA-256 и `ClamAvContentScanner`) **ДО** `DB::transaction()`. Внутри `DB::transaction()` (под `UploadIntent::lockForUpdate()`) вставляет `att_files` с `vaulter_blob_id`, `scan_status = 'clean'`, `scanned_at`, `scanner_version` и вызывает `BlobPins::pin($blob, 'att_file', $file->id)` в той же транзакции |
| `modules/files/Files/src/Application/Downloads/ServeReceipt.php` + `modules/files/Files/src/Presentation/Http/DownloadBytesController.php` | Переводится на потоковое чтение через `BlobCustody::readStream($file->vaulter_blob_id)` (расшифровка на лету без буферизации всего файла в RAM!) с проверкой `scan_status` и SHA-256; для исторических строк (`vaulter_blob_id IS NULL`) — контролируемый fallback на legacy `FilesDisk` |
| `modules/files/Files/src/Infrastructure/Erasure/FileErasureHandler.php` + `modules/files/Files/src/Infrastructure/Lifecycle/SubjectFileTombstone.php` | **`SubjectFileTombstone` мигрируется с прямого `Illuminate\Contracts\Filesystem\Factory::disk()` на `FileBytes` + `BlobCustody::unpinInTransaction()`!** Перед удалением проверяет и `FileRetentionLock`, и `att_legal_holds`. Для CAS-файлов снимает пин `('att_file', $file->id)` (физическое удаление блоба выполняет `vaulter:blobs:gc`), для исторических файлов (`vaulter_blob_id IS NULL`) вызывает `FileBytes::delete($file->storage_key)`. Тестируется на обоих типах файлов! |

### 3.3 Сохранение K2 (`files.commit_binding_v1`), исторический backfill и недопущение unscanned-файлов
SQL-функция `files.commit_binding_v1(prepared_operation_id uuid, expected_revision integer)` (`tools/bin/db:924-1112`) остаётся **100% неизменной** и продолжает работать с таблицами `files.att_prepared_attachments`, `files.att_prepared_attachment_files`, `files.att_files` (`id`, `version_number`, `sha256 IS NOT NULL`), `files.att_bindings`, `files.carrier_audit`, `files.carrier_outbox`.

Так как `commit_binding_v1` не читает новую колонку `att_files.scan_status`, защита от коммита непроверенных байтов обеспечивается **структурно до K2**:
1. **Новые загрузки (`AcceptBytes`):** байты проходят синхронный `ClamAvContentScanner` **ДО** вставки строки в `att_files`. Пока скан не вернул `ScanVerdict::Clean`, строка в `att_files` **не существует**, поэтому ни `files.attachments.prepare`, ни `files.commit_binding_v1` физически не могут сослаться на непроверенный или заражённый файл.
2. **Асинхронные/Drive-загрузки:** ревизии в статусе `scan_status IN ('pending', 'infected', 'failed')` отсекаются на входе `files.attachments.prepare` и `ServeReceipt` / `issue_read_grant` (fail-closed `409 Conflict` / `422 Unprocessable`).
3. **Исторические строки `att_files` и незавершённые K2 bindings:**
   - При миграции исторические строки, созданные до включения Vaulter CAS, получают `scan_status = 'legacy_unscanned'` (НИКОГДА не помечаются фальшивым `'clean'` без `v_scan_evidence`!).
   - Уже подготовленные до переключения `att_prepared_attachments` (TTL несколько минут) либо завершаются штатно, либо пере-подготавливаются; политика выдачи ранее созданных `DownloadReceipt` для `legacy_unscanned` контролируется явным конфигом `files.legacy_unscanned_download_policy = 'allow_until_backfill' | 'block'` с запуском фонового `v_scan_backfill_runs` (переводящего чистые исторические файлы в CAS + `scan_status = 'clean'` с записью `v_scan_evidence`, а заражённые — в карантин).

---

## 4. Профили `vaulter-drive` (`ProfileProvider` / `Profile`) и безопасная доставка зашифрованных документов

### 4.1 Безопасная доставка зашифрованных блобов и единый ключ `stream_url` (Audit A2 #31; Audit B2 #13)
В реальном `Vaulter\Drive\Content\ContentDelivery::directUrl()` (`packages/drive/src/Content/ContentDelivery.php:57-66`) жёстко зашиты три инварианта:
1. Требуется `$this->downloads->deliveryMode === 'direct_signed'`.
2. Требуется `$ttlSeconds` в диапазоне `1..$this->downloads->directTtlSeconds` (и верхняя политика Edufy `<= 300s`: любое значение `<= 0` или `> 300s` **строго отклоняется** с кодом `files.grants.ttl_exceeds_300s` — молчаливое обрезание TTL запрещено!).
3. **Прямой S3 URL принудительно ЗАПРЕЩЁН для зашифрованных блобов (`$blob->encryption_key_id !== null`)**, поскольку `Storage::disk()->temporaryUrl()` отдаёт сырой шифротекст XChaCha20-Poly1305, который браузер/клиент не сможет расшифровать.

Поэтому в Edufy действуют два чётко разделённых режима доставки, возвращающих **единый ключ URL `stream_url`** в ответе `files.documents.issue_read_grant` и `files.commerce_assets.issue_read_grant` (НИКАКИХ `url` / `grant_url` / `temporary_url`!):
- **Режим `stream_grant` (ОБЯЗАТЕЛЕН для `billing_legal_docs` и `crm_school_vault`, а также для любого зашифрованного блоба с `encryption_key_id !== null`):**
  1. `files.documents.issue_read_grant` (или `files.commerce_assets.issue_read_grant`) проверяет права `actor_id`, `tenant_id`, наличие `scan_status = 'clean'` на выбранной `revision_id` и TTL (`1..300s`, по умолчанию `120s`, строгий отказ при `> 300s`).
  2. Создаёт одноразовую или короткоживущую подписанную запись гранта в **`att_document_stream_grants`** (`id uuid PK`, `token_hash char(64) NOT NULL UNIQUE`, `tenant_id uuid NOT NULL`, `drive_id uuid NOT NULL`, `node_id uuid NOT NULL`, `revision_id uuid NOT NULL`, `blob_id uuid NOT NULL`, `actor_id uuid NOT NULL`, `caller_service varchar(64) NOT NULL`, `content_type varchar(128) NOT NULL`, `disposition varchar(24) NOT NULL`, `expires_at timestamptz NOT NULL`, `revoked_at timestamptz NULL`, `created_at timestamptz NOT NULL` — **БЕЗ `ON DELETE RESTRICT` FK**, блокирующего законный purge после снятия hold; см. §6.2!).
  3. Возвращает `delivery_mode = 'stream_grant'` и **`stream_url`** вида `https://files.edufy.internal/internal/v1/documents/grants/{grant_id}/stream`.
  4. Stream-контроллер (поверх `ContentDelivery::stream()` / `BlobStore::read()`) повторно проверяет `clock_timestamp() < expires_at`, `revoked_at IS NULL`, актуальные права актора и `scan_status = 'clean'`, потоково расшифровывает точную `FileRevision` (гарантируя чтение старой ревизии даже после появления новой!) через `EncryptedReadStream` с проверкой целостности (AEAD Poly1305 + exact `size_bytes` + `sha256`), выставляет `Content-Disposition: attachment` для всех не-inline MIME и пишет запись аудита в `v_activity`.
- **Режим `direct_signed` (`S3DirectContentUrlSigner` implements `Vaulter\Media\Contracts\Cas\DirectContentUrlSigner`):**
  - Разрешён **ИСКЛЮЧИТЕЛЬНО** для явно помеченных незашифрованных не-ПДн учебных материалов в профиле `school_materials` (`v_blobs.encryption_key_id IS NULL`), с TTL строго `1..300s` (отказ на `<= 0` или `> 300s`) и `ResponseContentDisposition: attachment` для не-PDF/не-image MIME; возвращаемая ссылка также передаётся клиенту в поле **`stream_url`**.

### 4.2 Точные 3 профиля через `ProfileProvider` / `Profile` (НЕ несуществующий `DriveProfile`!)
В `vaulter-drive` профили определяются подклассами **`Vaulter\Drive\Profiles\ProfileProvider`** с методом `abstract public function profile(Profile $profile): Profile`, регистрируемыми в `config/vaulter-drive.php` (`profiles.providers`) и замораживаемыми через `ProfileRegistry::freeze()`. Единый ключ CRM-профиля везде: **`crm_school_vault`** (НИКОГДА `school_crm_vault`!).

Типа документа `vaulter/editor-pro` в upstream **не существует**: `vaulter-editor-pro-review` и `vaulter-editor-pro-exchange` работают поверх `vaulter/rich-text` под runtime-гейтами `Tariffler` (см. Спецификацию 11 §3 — статический `Profile::documentTypes()` НЕ заменяет per-tenant проверку!).

| Ключ профиля (`Profile::key()`) | Класс `ProfileProvider` | Назначение и владельцы (`owner_type:owner_id`) | Шифрование DEK | Доставка | Legal Hold по умолчанию | Разрешённые `documentTypes()` | `permissionDriver` |
|---|---|---|---|---|---|---|---|
| **`billing_legal_docs`** | `BillingLegalDocsProfileProvider` | Юридические документы `Billium` (счета, акты, УПД, кредит-ноты, исправления, госконтракты, чеки 54-ФЗ). Владелец: `billing_account:<uuid>` | **Обязательно (`wrapped_dek`)** | Только **`stream_grant`** (`stream_url`, TTL `1..300s`, дефолт `120s`; `directUrl` запрещён) | **402-ФЗ ст. 29 (`(reportingYear + minYears + 1)-01-01T00:00:00Z`, `minYears >= 5`)** в `att_legal_holds` в той же TX + `keep_forever = true`; `trashRetentionDays(3650)` | `[]` (только бинарные immutable PDF/XML) | `edufy_billing_docs` |
| **`crm_school_vault`** | `CrmSchoolVaultProfileProvider` | Школьная CRM: досье абитуриентов, договоры с родителями (redlining через `vaulter-editor-pro` поверх `vaulter/rich-text`), сканы справок, приказы `org_process_instances`, сметы (`vaulter-sheets`). Владелец: `school_crm:<school_uuid>` | **Обязательно (`wrapped_dek`, 152-ФЗ)** | Только **`stream_grant`** (`stream_url`, аудит каждого скачивания в `v_activity`) | По политике школы (`litigation_hold` / `regulatory_audit`); `trashRetentionDays(90)` | `['vaulter/rich-text', 'vaulter/markdown', 'vaulter/spreadsheet']` (per-tenant gating в runtime!) | `edufy_crm_vault` |
| **`school_materials`** | `SchoolMaterialsProfileProvider` | Учебные и методические материалы, цифровые товары `Marketplace`, рабочие тетради/таблицы, библиотеки контента `SchoolOrg`/`ContentStudio`. Владелец: `school:<school_uuid>` / `ministry:<ministry_uuid>` | По умолчанию `wrapped_dek`; для публичных не-ПДн курсовых ассетов допускается незашифрованный диск `school_public_cas` | `stream_grant` для зашифрованных; `direct_signed` (`1..300s`) только при `encryption_key_id IS NULL` | По политике retention (`privacy.att_retention_floor_days`); `trashRetentionDays(30)` | `['vaulter/rich-text', 'vaulter/markdown', 'vaulter/spreadsheet']` (per-tenant gating в runtime!) | `edufy_school_materials` |

Пример декларации `BillingLegalDocsProfileProvider`:
```php
final class BillingLegalDocsProfileProvider extends ProfileProvider
{
    public function profile(Profile $profile): Profile
    {
        return $profile
            ->key('billing_legal_docs')
            ->owners(BillingAccountDriveOwner::class)
            ->disk('files_cas')
            ->defaultQuota(100 * 1024 * 1024 * 1024)
            ->uploads(new UploadPolicy(
                maxFileSize: 500 * 1024 * 1024,
                allowedMimeTypes: ['application/pdf', 'application/xml', 'text/xml'],
                requireScan: true,
                scanMode: 'blocking',
                scanPolicyVersion: '2026-11-v1',
            ))
            ->permissionDriver('edufy_billing_docs')
            ->grants(true)
            ->shareLinks(false)
            ->comments(false)
            ->revisionLimit(null) // Все ревизии юридически значимых документов сохраняются
            ->trashRetentionDays(3650);
    }
}
```

---

## 5. Tenancy Bridge (`toVaulterHostUuid()`) и потабличная матрица `TenantSqlCarrierPolicies` (31 активная + 2 опциональные таблицы)

### 5.1 Разделение `toDomainTenantRef()` и `toVaulterHostUuid()` при `ids.host_keys = 'uuid'` (Audit A2 #16)
Поскольку `vaulter.ids.host_keys = 'uuid'`, все `HK`-колонки Vaulter (`tenant_id`, `owner_id`, `created_by`, `actor_id`, `subject_id`) имеют нативный тип **`uuid`** в PostgreSQL. Префиксные строки вроде `'school:<uuid>'` или `'platform:installation'` вызывают ошибку парсера PostgreSQL `invalid input syntax for type uuid`!

Поэтому доменная ссылка и DB host key строго разделены:
- **`toDomainTenantRef(): string`** (для доменных событий, Wire-аудита, `owner_ref`):
  - `'school:<uuid>'` | `'ministry:<uuid>'` | `'person:<uuid>'` | `'platform:installation'`.
- **`toVaulterHostUuid(): string`** (используется `EdufyVaulterTenantResolver::current()` / `tenantOf()` для всех PG `uuid`-колонок Vaulter):
  - Для `school` / `ministry` / `club` / `person`: возвращает канонический **36-символьный lowercase UUID** (`$key->id`, проверенный регуляркой `/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D`).
  - Для `platform` (с явным разрешённым `purpose` для platform-операций): возвращает детерминированный настроенный installation UUID **`edufy_platform_tenant_uuid`** (например `00000000-0000-7000-8000-000000000001`, переменная `VAULTER_EDUFY_PLATFORM_TENANT_UUID` в хост-конфиге `apps/files/config/files.php` — `files.vaulter.edufy_platform_tenant_uuid`, а НЕ внутри `config/vaulter.php`, так как `VaulterOptions::fromArray()` вызывает `rejectUnknownKeys()` на 11 ключах ядра!).
  - В состоянии `missing` (контекст тенанта не установлен): **строго бросает `ScopeRequired`**, НИКОГДА не возвращает `null`, `'school:<uuid>'` или `'platform:installation'`!
- Региональные/министерские/сетевые скоупы передаются через `Selection::tenant(new IsolationIdentity('ministry', $ministryUuid), $profile, [$hierarchyExt])` (или `Selection::single(...)` с `$hierarchyExt`), а НЕ через `Selection::central()` с extensions (так как `Selection::central(ProfileRef)` не принимает extensions!).
- При активном `vaulter.tenancy.rls = true` внутри транзакции устанавливается `SELECT set_config('vaulter.tenant_id', ?, true)` со значением `toVaulterHostUuid()`.

### 5.2 Полная потабличная матрица `Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies` (31 активная базовая + 2 опциональные Webhooks = 33 известных, БЕЗ масок `v_*`!) (Audit A2 #45)
В `Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies::rule(TenantSqlCarrierRule $rule)` (`packages/kernel/src/Tenancy/TenantSqlCarrierPolicies.php:25-39`) **запрещены wildcard-маски (`v_*`)**: каждое имя таблицы проверяется regex `/^[a-z_][a-z0-9_]*$/` и должно быть перечислено явно и уникально. Все таблицы живут в схеме `files`, принадлежат `files_owner` и регистрируются в `architecture/manifests/data-ownership.json` (`owner_service = 'files'`).

#### Профиль по умолчанию Edufy (`vaulter.modules.webhooks = false`): **31 активная базовая таблица `v_*`** (+ 2 таблицы `att_*` хранилища)

| Класс правила `TenantSqlCarrierRule` | Активно (дефолт) | Точный список активных таблиц | Механизм изоляции тенанта | Проверка SQL-гарда |
|---|---:|---|---|---|
| **`VaulterDirectTenantUuidCarrierRule`** | **20 `v_*`** (+ `att_legal_holds`, `att_document_stream_grants`) | **Core (1):** `v_outbox`<br>**Media (1):** `v_blobs`<br>**Drive (15):** `v_drives`, `v_nodes`, `v_files`, `v_file_revisions`, `v_scan_policy_states`, `v_scan_obligations`, `v_scan_backfill_runs`, `v_scan_evidence`, `v_node_grants`, `v_node_shares`, `v_node_user_states`, `v_upload_sessions`, `v_activity`, `v_drive_change_heads`, `v_drive_changes`<br>**Documents (3):** `v_node_comments`, `v_documents`, `v_document_revisions`<br>**Vault `att_*` (2):** `att_legal_holds`, `att_document_stream_grants` | Прямая колонка `tenant_id uuid` (`HostKeyColumns`, проиндексирована) + `vaulter.tenant_id` GUC | Требует предикат `tenant_id = :active_tenant_uuid` (или явный `Tenancy::without()` под системным platform-контекстом для maintenance-команд `vaulter:blobs:gc`, `vaulter:trash:purge`, `vaulter:relay`) |
| **`VaulterIdempotencyCarrierRule`** | **1 `v_*`** | **Core (1):** `v_idempotency_keys` | Прямая пара `tenant_kind varchar(16)` + `tenant_id varchar(191)` (**НЕ** `HostKeyColumns`, строковое представление 36-char UUID!) | Требует строковое совпадение `tenant_id = :active_tenant_uuid_str` и `tenant_kind` в non-platform контексте |
| **`VaulterIndirectParentFkCarrierRule`** | **9 `v_*`** | **Core (1):** `v_outbox_deliveries` (via `event_id`/`outbox_seq` → `v_outbox`)<br>**Media (1):** `v_blob_references` (FK `blob_id` → `v_blobs`)<br>**Drive (3):** `v_file_revision_blobs` (FK `file_revision_id` → `v_file_revisions`, `blob_id` → `v_blobs`), `v_scan_requests` (FK `obligation_id` → `v_scan_obligations`), `v_upload_parts` (FK `upload_session_id` → `v_upload_sessions`)<br>**Documents (4):** `v_document_payloads` (PK/FK `document_id` → `v_documents`), `v_document_sync_states` (PK/FK `document_id` → `v_documents`), `v_document_revision_payloads` (PK/FK `revision_id` → `v_document_revisions`), `v_document_revision_sync_states` (PK/FK `revision_id` → `v_document_revisions`) | Косвенная изоляция через FK на родительскую таблицу с `tenant_id` (у самой дочерней таблицы колонки `tenant_id` нет!) | Разрешает SQL только если (а) запрос содержит `JOIN`/`WHERE parent_fk IN (...)` к родительской таблице, либо (б) вызывается из проверенного call-stack внутри `Vaulter\*` после захвата/проверки родителя текущего тенанта; запрещает неквалифицированный `SELECT *` в tenant-контексте |
| **`VaulterRelayRegistryCarrierRule`** | **1 `v_*`** | **Core (1):** `v_outbox_consumers` | Глобальный реестр outbox-потребителей процесса (PK `consumer_id`, нет `tenant_id`) | Разрешён ТОЛЬКО в platform/relay контексте (`vaulter:relay`, `vaulter:outbox:prune`, health-check); запрещён из пользовательских tenant-запросов |

#### Опциональный модуль Webhooks (`vaulter.modules.webhooks = true`, ВЫКЛЮЧЕН по умолчанию): **+2 опциональные таблицы `v_*`**

| Класс правила `TenantSqlCarrierRule` | Опц. | Точный список опциональных таблиц | Условие установки |
|---|---:|---|---|
| **`VaulterDirectTenantUuidCarrierRule`** | **+1** | `v_webhook_endpoints` (`tenant_id uuid`) | Устанавливается и регистрируется в `data-ownership.json` **ТОЛЬКО** при `vaulter.modules.webhooks = true` |
| **`VaulterIndirectParentFkCarrierRule`** | **+1** | `v_webhook_deliveries` (FK `endpoint_id` → `v_webhook_endpoints`) | Устанавливается и регистрируется в `data-ownership.json` **ТОЛЬКО** при `vaulter.modules.webhooks = true` |

*(Контроль полноты: в целевом профиле по умолчанию `20 + 1 + 9 + 1 = 31` активная базовая таблица `v_*` + `43` таблицы спутников из Спецификации 11 = **74 активных таблицы `v_*`**; при включении опциональных Webhooks — `33` базовых + `43` спутников = **76 известных таблиц `v_*`** во всех 5 репозиториях. Boot/schema-тест обязан проверять отсутствие необъявленных таблиц в каждом профиле!)*

---

## 6. Единый транзакционный `NodeDeletionGuard`, симметричные блокировки и 402-ФЗ ст. 29

### 6.1 Единый Upstream SPI `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` в `axiomasoft/vaulter-drive` (Audit A2 #8)
В `vaulter@20db86fb9` флаг `v_file_revisions.keep_forever` защищает только от `PruneRevisionsCommand`, но НЕ блокирует `TrashNodeAction`, `PurgeNodeAction`, `DeleteDriveAction`, `PurgeDriveStepAction::finish` и `PurgeTrashCommand`. В upstream PR (задача P3.1, см. также Спецификацию 05 §1.1) добавляются строго единые namespace и DTO:
- **Интерфейс:** `Vaulter\Drive\Contracts\Security\NodeDeletionGuard` (`#[Spi(kind: SpiKind::Implement, since: '1.0')]`):
  ```php
  public function assertDeletable(NodeDeletionCheck $check): void;
  ```
- **DTO:** `Vaulter\Drive\Data\Security\NodeDeletionCheck`:
  ```php
  final readonly class NodeDeletionCheck
  {
      /** @param list<string> $ancestorNodeIds */
      public function __construct(
          public string $operation,       // 'trash_node' | 'purge_node' | 'delete_drive' | 'purge_drive_finish' | 'delete_file_revision'
          public ?string $tenantId,
          public string $driveId,
          public ?string $nodeId,
          public array $ancestorNodeIds,  // заполняется Drive-экшеном ВНУТРИ той же заблокированной транзакции!
          public ?string $fileId,
          public ?string $revisionId,
          public string $actorRef,
      ) {}
  }
  ```
- **Исключение:** `Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException` (HTTP `423 Locked`, код `vaulter.drive.deletion_blocked_by_hold`, поля `$reason` и `?DateTimeImmutable $holdUntil`).
- **Дефолт в upstream:** `AllowNodeDeletionGuard` (no-op `assertDeletable()`, 100% BC). При отказе бросается `NodeDeletionBlockedException` с полным откатом транзакции.
- **Точные точки вызова (все 5 путей удаления, внутри `VaulterDatabase::transaction()` СТРОГО ПОСЛЕ захвата блокировок):**
  1. `packages/drive/src/Actions/Trash/TrashNodeAction.php` (`operation: 'trash_node'`, после `lockAggregate('drives')` + `tree->lock($subtreeIds)` + сбора `$ancestorNodeIds`).
  2. `packages/drive/src/Actions/Trash/PurgeNodeAction.php` (`operation: 'purge_node'`, после `lockAggregate('drives')` + `tree->lock($subtreeIds)` + сбора `$ancestorNodeIds` — автоматически защищает и `packages/drive/src/Console/PurgeTrashCommand.php`, который ловит `NodeDeletionBlockedException`, логирует и продолжает batch!).
  3. `packages/drive/src/Actions/Drives/DeleteDriveAction.php` (`operation: 'delete_drive'`, после `lockAggregate('drives')` + `drives->lock($driveId)`).
  4. `packages/drive/src/Actions/Drives/PurgeDriveStepAction.php::finish()` (`operation: 'purge_drive_finish'`, после `lockAggregate('drives')` + `lockForUpdate()` — блокирует финальное удаление диска, если на диске или потомке появился активный hold!).
  5. `packages/drive/src/Actions/Files/DeleteFileRevisionAction.php` (`operation: 'delete_file_revision'`, после `lockAggregateShared('drives')` + `tree->lock([$node->id])` + сбора `$ancestorNodeIds` + `files->lockForUpdate()` + `versions()->lockForUpdate()`).

### 6.2 Единая схема `files.att_legal_holds` (1:1 с PHP-адаптером!), очистка `att_document_stream_grants` и матрица гонок (Audit A2 #8, #29)
Эталонная реализация: [examples/php/vaulter_legal_hold_middleware_and_storage.php](../examples/php/vaulter_legal_hold_middleware_and_storage.php).

**Точный DDL `files.att_legal_holds` (100% 1:1 с `ApplyLegalHoldService` и `EdufyLegalHoldDeletionGuard`):**
```sql
CREATE TABLE files.att_legal_holds (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    tenant_id uuid NOT NULL,
    drive_id uuid NOT NULL,
    -- БЕЗ ON DELETE RESTRICT FK к v_drives / v_nodes: исторические released holds ОБЯЗАНЫ
    -- переживать законный purge диска/узла! Активный hold блокирует удаление исключительно
    -- через NodeDeletionGuard под симметричными блокировками FOR UPDATE.
    target_kind varchar(16) NOT NULL CHECK (target_kind IN ('drive', 'subtree', 'node', 'file', 'revision')),
    target_id uuid NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    reason varchar(64) NOT NULL CHECK (reason IN ('statutory_accounting_402fz', 'litigation_hold', 'regulatory_audit')),
    status varchar(16) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'released')),
    document_category varchar(40) NOT NULL DEFAULT 'general',
    reporting_year smallint NULL CHECK (reporting_year IS NULL OR reporting_year BETWEEN 2000 AND 2200),
    statutory_floor_until timestamptz NOT NULL,
    hold_until timestamptz NULL,
    applied_by varchar(128) NOT NULL,
    released_by varchar(128) NULL,
    released_at timestamptz NULL,
    created_at timestamptz NOT NULL,
    updated_at timestamptz NOT NULL,
    CHECK (target_kind <> 'drive' OR target_id = drive_id),
    CHECK (hold_until IS NULL OR hold_until >= statutory_floor_until),
    CHECK ((status = 'released') = (released_at IS NOT NULL) AND (released_at IS NULL) = (released_by IS NULL))
);
CREATE INDEX att_legal_holds_active_target_idx
    ON files.att_legal_holds (drive_id, target_kind, target_id)
    WHERE status = 'active' AND released_at IS NULL;
CREATE INDEX att_legal_holds_active_drive_idx
    ON files.att_legal_holds (drive_id)
    WHERE status = 'active' AND released_at IS NULL;
```

- **Инвариант `drive`-hold при записи:** `ApplyLegalHoldService::apply()` при `$targetKind === 'drive'` **обязан проверить `$targetId === $driveId`** (дублируется SQL-ограничением `CHECK (target_kind <> 'drive' OR target_id = drive_id)`), чтобы hold нельзя было записать под чужим `target_id`!
- **Предикат активности hold:** `status = 'active' AND released_at IS NULL AND (hold_until IS NULL OR clock_timestamp() < hold_until)`.
- **Законный purge и `att_document_stream_grants` (Audit A2 #29):** `att_document_stream_grants` НЕ использует блокирующий `ON DELETE RESTRICT` FK на `v_file_revisions`, а `EdufyLegalHoldDeletionGuard` (после успешного прохождения проверки отсутствия активных holds в операциях `purge_node`, `purge_drive_finish`, `delete_file_revision`) очищает истёкшие/отозванные (и относящиеся к законно удаляемой ревизии) строки `att_document_stream_grants` **внутри той же транзакции ДО удаления `v_file_revisions`**.

**Единый строгий порядок блокировок (исключает дедлоки и race windows):**
```
T (VaulterDatabase drive aggregate lock:
     EXCLUSIVE для delete_drive / purge_drive_finish / trash_node / purge_node / move_node / apply_legal_hold(drive|subtree)
     SHARED    для delete_file_revision / apply_legal_hold(node|file|revision))
  -> D (v_drives FOR UPDATE — только delete_drive, purge_drive_finish и apply_legal_hold(drive))
  -> N (v_nodes FOR UPDATE ORDER BY id ASC)
  -> F (v_files FOR UPDATE ORDER BY id ASC)
  -> R (v_file_revisions FOR UPDATE ORDER BY id ASC)
  -> H (att_legal_holds FOR UPDATE / FOR SHARE ORDER BY id ASC)
```

**Матрица 2-соединенческих гонок (обязательные PG-интеграционные тесты в ОБА порядка!):**

| Сценарий гонки (Conn A vs Conn B) | Порядок 1: Hold (Conn A) первым захватил lock | Порядок 2: Delete (Conn B) первым захватил lock | Точка сериализации |
|---|---|---|---|
| `apply_legal_hold(drive)` vs `DeleteDriveAction` / `PurgeDriveStepAction::finish` | A коммитит hold на `drive` (`target_id === drive_id`) → B входит, `NodeDeletionGuard::assertDeletable` видит hold → **423 Locked**, drive остаётся `active` | B переводит drive в `deleting` / завершает purge и коммитит → A входит, видит `status = 'deleting'` или отсутствие диска → **409 Conflict**, hold не создаётся | `EXCLUSIVE T(drive)` → `D(v_drives)` |
| `apply_legal_hold(subtree on parent P)` vs `TrashNodeAction`/`PurgeNodeAction` на потомке `C` | A коммитит `subtree`-hold на `P` → B входит, `NodeDeletionCheck::$ancestorNodeIds` содержит `P` → **423 Locked** | B удаляет/корзинит `C` (или `P`) → если удалён `P`, A видит `trashed_at IS NOT NULL` и отказывает; если удалён только `C`, A накладывает hold на оставшееся живое поддерево `P` | `EXCLUSIVE T(drive)` |
| `apply_legal_hold(subtree on parent P)` vs `DeleteFileRevisionAction` на файле `F` внутри `P` | A держит `EXCLUSIVE T(drive)`, коммитит `subtree`-hold на `P` → B получает `SHARED T`, собирает `$ancestorNodeIds` (содержит `P`) → **423 Locked** | B держит `SHARED T` → удаляет non-head ревизию и коммитит → A получает `EXCLUSIVE T` и накладывает hold на `P` | `EXCLUSIVE T` vs `SHARED T` |
| `apply_legal_hold(node/file/revision)` vs `TrashNodeAction`/`PurgeNodeAction` | A держит `SHARED T` + `N/F/R`, коммитит hold → B получает `EXCLUSIVE T`, `NodeDeletionGuard` находит hold по точному `(target_kind, target_id)` → **423 Locked** | B держит `EXCLUSIVE T`, удаляет/корзинит поддерево → A получает `SHARED T`, не находит живой узел/файл/ревизию → **409/404** | `SHARED T` vs `EXCLUSIVE T` |
| `apply_legal_hold(file/revision)` vs `DeleteFileRevisionAction` на том же файле/ревизии | A держит `SHARED T -> N -> F [-> R]`, коммитит hold → B ждёт на `N` → входит, `NodeDeletionGuard` видит hold → **423 Locked** | B держит `SHARED T -> N -> F -> R`, удаляет ревизию → A ждёт на `N` → входит, не находит ревизию → **404/409** | `N -> F -> R` (идентичный порядок!) |

### 6.3 Серверный расчёт обязательного минимума по 402-ФЗ ст. 29 (Audit A2 #30; Audit B2 #15)
- **Серверный маппинг публичного `document_category`:**
  - `invoice | act | upd | credit_note | correction` → внутренняя категория хранения **`accounting_primary`** (плюс `tax_register`).
  - Конфигурируемый срок ограничен снизу законом: **`$minYears = max(5, $configuredMinYears)`** — конфигурация НИКОГДА не может задать срок меньше 5 лет!
- **Исключительная верхняя граница (UTC):**
  - `StatutoryRetentionCalculator::statutoryFloor()` вычисляет законодательный минимум как **`(reportingYear + minYears + 1)-01-01T00:00:00Z`** (полночь 1 января года, следующего за окончанием 5-летнего срока после отчётного года!).
  - В сочетании с предикатом **`clock_timestamp() < hold_until`** это защищает **ВСЮ последнюю секунду** `31 декабря 23:59:59.999999Z` пятого года!
  - *Обязательный граничный тест через публичный Wire-вызов:* счёт-фактура/УПД с `document_category = 'invoice'` и `reporting_year = 2026` (даже выпущенный **15 января 2026**) получает **`statutory_floor_until = 2032-01-01T00:00:00Z`** (`clock_timestamp() < '2032-01-01T00:00:00Z'` истинно в `2031-12-31T23:59:59.999999Z`!).
- Клиентский `requested_until`:
  - В прошлом (`<= now`) → немедленный `400/422` (`files.legal_hold.until_in_past`).
  - Меньше `statutory_floor_until` → немедленный `409 Conflict` (`files.legal_hold.below_statutory_floor`).
  - `null` (или опущен при `litigation_hold`) → бессрочный hold (строго сильнее любого конечного срока).
- **Административный API (`files.documents.apply_legal_hold`) НИКОГДА не может сократить срок ниже `statutory_floor_until`** (даже при наличии роли `platform-admin`!); сокращение добровольного срока *выше* законодательного минимума допустимо только отдельной привилегированной операцией с обязательной аудит-записью в `carrier_audit`.

---

## 7. Межсервисные Wire-контракты `Files` (`ContractCatalog`-валидный формат — 7 vault + 1 commerce_assets = 8 операций)

Эталонные артефакты (проверены живыми `Edufy\Wire\Contracts\ContractCatalog` + `SchemaValidator` и правилом путей `tools/bin/contracts:113`):
- [examples/contracts/files_documents_operations_catalog.json](../examples/contracts/files_documents_operations_catalog.json) — полный фрагмент `contracts/files/http/v1/operations.json` + все 16 JSON Schema 2020-12 для всех **8** операций (`7` vault включая `files.documents.uploads.init` + `files.commerce_assets.issue_read_grant`).
- [examples/contracts/files_documents_store_immutable.json](../examples/contracts/files_documents_store_immutable.json) — полный пакет `catalog_entry` + закрытая `request_schema` + `response_schema` для `files.documents.store_immutable`.

### 7.1 Единый реестр 8 новых операций `contracts/files/http/v1/operations.json` (Audit A2 #31; Audit B2 #12, #13, #34; Audit A3 #16; Audit B3 #8)

| ID операции | Метод и 2-сегментный путь (`contracts:113`) | Тип / Idempotency | Потребители | Назначение и канонические поля запроса/ответа |
|---|---|---|---|---|
| **`files.documents.uploads.init`** | `POST /internal/v1/document-uploads/init` | `command` / `30d` / `default` | `commerce`, `admin` | Выделенная Vaulter-операция инициализации staged upload для крупных документов (`> 15 MiB`, до **500 MiB** — **НИКОГДА не использовать legacy `files.uploads.create` на `att_uploads` с лимитом 32 MiB!**). Запрос: `{drive_profile, owner_ref, filename, content_type, total_size_bytes (1..524288000), expected_sha256, chunk_size_bytes?}`. Аллоцирует реальную строку **`v_upload_sessions`** в Vaulter, привязанную к `(tenant_id, drive_id, created_by)`. Ответ `data.result`: **`{staged_upload_id, drive_id, upload_chunk_url, complete_url, expires_at, max_bytes}`** |
| **`files.documents.store_immutable`** | `POST /internal/v1/documents/store-immutable` | `command` / `30d` / `sensitive` | `commerce`, `school` | Закрытый `payload`: `drive_profile`, `folder_path`, `filename`, `content_type`, `document_category` (`invoice\|act\|upd\|credit_note\|correction\|crm_contract`), `reporting_year` (`int`), `legal_hold: {reason: 'statutory_accounting_402fz'\|'litigation_hold'\|'regulatory_audit', requested_until?}`, плоский string-only `properties: map<string,string>`, плюс `oneOf: [{content_base64 <= 15MiB, expected_sha256}, {staged_upload_id, expected_sha256}]` (**БЕЗ `byte_size` и БЕЗ `upload_key` на верхнем уровне!**). Закрытый ответ `data.result` (1:1 с `files_documents_store_immutable.json:272-286`): `{drive_id, node_id, file_id, revision_id, blob_ref, sha256, size_bytes, encrypted, scan_status, legal_hold_id, statutory_floor_until, effective_hold_until}` (**БЕЗ `hold_until` и БЕЗ `replayed` внутри `data.result`** — признак повтора передаётся Wire-заголовком `Edufy-Idempotent-Replay: true`!) |
| **`files.documents.issue_read_grant`** | `POST /internal/v1/documents/issue-read-grant` | `query` / `30d` / `default` | `commerce`, `school`, `admin`, `student` | Запрос: `{node_id, revision_id, blob_ref, actor_id, ttl_seconds (1..300), purpose, disposition?}`. Проверяет ACL + `scan_status='clean'` + `ttl_seconds <= 300`. Ответ: `{grant_id, delivery_mode, stream_url, expires_at, node_id, revision_id, blob_ref, sha256, content_type, size_bytes, encrypted}` (**единый ключ `stream_url`!**) |
| **`files.documents.apply_legal_hold`** | `POST /internal/v1/documents/apply-legal-hold` | `command` / `30d` / `sensitive` | `commerce`, `school`, `admin` | Ставит/продлевает hold на `drive`/`subtree`/`node`/`file`/`revision` с симметричной блокировкой, проверкой `target_id === drive_id` на drive-hold и серверным расчётом `statutory_floor_until` (402-ФЗ). Ответ: `{legal_hold_id, drive_id, target_kind, target_id, reason, effective_hold_until, statutory_floor_until, created_at}` |
| **`files.documents.verify_integrity`** | `POST /internal/v1/documents/verify-integrity` | `query` / `30d` / `sensitive` | `commerce`, `school`, `admin` | Запрос: `{node_id, revision_id?, expected_sha256?}`. Потоково расшифровывает через `BlobStore::read()`, пересчитывает фактический SHA-256 и сверяет с `v_blobs.sha256` и `expected_sha256`, проверяет `scan_status` и активный hold. Ответ: `{node_id, revision_id, blob_ref, verified, actual_sha256, expected_sha256, size_bytes, encrypted, scan_status, has_active_legal_hold, effective_hold_until}` |
| **`files.drive.nodes.list`** | `POST /internal/v1/drive-nodes/list` | `query` / `30d` / `default` | `admin`, `school` | Постраничный список узлов Drive для Admin BFF и CRM (`drive_profile`, `owner_ref`, `parent_node_id`, `include_trashed`, `limit`, `cursor`). Ответ: `{drive_id, items: [{node_id, parent_node_id, kind, name, content_type, size_bytes, revision_id, blob_ref, encrypted, scan_status, active_legal_hold_until, updated_at}], next_cursor}` |
| **`files.crm_vault.ensure_folder`** | `POST /internal/v1/crm-vault/ensure-folder` | `command` / `30d` / `default` | `school`, `public`, `commerce` | Идемпотентно создаёт Drive `crm_school_vault` и дерево папок (`/leads/{id}`, `/contracts/{id}`, `/students/{id}/admissions`) с string-only `properties`. Ответ: `{drive_id, node_id, folder_path, created}` |
| **`files.commerce_assets.issue_read_grant`** | `POST /internal/v1/commerce-assets/issue-read-grant` | `query` / `30d` / `default` | `commerce` | Выделенная операция для `Marketplace` (Commerz) выдачи доступа к купленному цифровому активу (закрывает Audit B2 #34 — НЕ использует community-only `files.references.visibility`!). Запрос: `{node_id, revision_id, blob_ref, actor_id, order_id, ttl_seconds (1..300), purpose, disposition?}`; проверяет `caller === 'commerce'`. Ответ: `{grant_id, delivery_mode, stream_url, expires_at, node_id, revision_id, blob_ref, sha256, content_type, size_bytes, encrypted}` |

### 7.2 Вынос stage + ClamAV за пределы транзакции `PostgresIdempotencyRegistry::runCommand()`, replay после истечения upload-сессии и `v_upload_sessions` (Audit A2 #32; Audit A3 #17; Audit B3 #8)
`PostgresIdempotencyRegistry::runCommand()` (`packages/wire/src/Server/PostgresIdempotencyRegistry.php:34-63`) открывает PostgreSQL-транзакцию вокруг command-обработчика и запрещает сетевой/внешний I/O внутри неё. В `Edufy\Wire\Server\HandlerRegistry::bind($id, $handler, $authorize, $prepare, $revalidate)` (`packages/wire/src/Server/HandlerRegistry.php:37`) предусмотрена штатная фаза **`$prepare`**, вызываемая `WireKernel::handle()` (строка 84) **ДО** входа в `WireKernel::dispatch()` (строка 112):

1. **Фаза 1 — `$authorize(OperationRequest): string` (вне TX):** проверяет сервис-вызывающего, `scope`, права на `drive_profile` и `properties['owner_ref']` (при наличии), возвращает стабильный `authorization_binding`.
2. **Фаза 2 — `StoreImmutableHandler::prepareCommand(OperationRequest $request, string $hash, string $binding): void` (вне TX — все I/O операции!):**
   - **ОБЯЗАТЕЛЬНЫЙ ШАГ 0 (до любой проверки `v_upload_sessions` и блобового I/O! Audit A3 #17):**
     1. Вызвать `$stored = $this->idempotencyRegistry->find($request->caller->service, $request->operationId)`.
     2. Если `$stored !== null`: проверить `hash_equals($stored->authorizationBinding, $binding)` (иначе `WireException(ErrorCode::Forbidden)`) и `hash_equals($stored->inputHash, $hash)` (иначе `WireException(ErrorCode::IdempotencyConflict)`), и **НЕМЕДЛЕННО ВЕРНУТЬСЯ (`return;`)** — **БЕЗ** проверки `v_upload_sessions.expires_at` (`ErrorCode::Invalid` / HTTP `422`) и **БЕЗ** сканирования/чтения байтов! После этого `WireKernel::dispatch()` (строки 112–121) перепроверит запись под блокировкой и вернёт сохранённый ответ `200` с заголовком `Edufy-Idempotent-Replay: true` даже **ПОСЛЕ** истечения срока `v_upload_sessions.expires_at`!
   - Только если `$stored === null` (первое выполнение): разрешает источник байтов (`oneOf`):
     - **`content_base64` (inline `<= 15 MiB`):** строгое `base64_decode(..., true)`, проверка `strlen($bytes) <= 15_728_640` и `hash('sha256', $bytes) === $expectedSha256`.
     - **`staged_upload_id` (resumable staging `> 15 MiB` до 500 MiB через `files.documents.uploads.init`, строго по реальным колонкам `DriveSchema.php:475`!):**
       - Читает строку `v_upload_sessions` (созданную операцией `files.documents.uploads.init` и завершённую через `complete_url` — никогда `att_uploads`!) по `upload_id = :staged_upload_id` (колонки реального DDL: `tenant_id`, **`drive_id`**, **`created_by`**, `status`, `total_size_bytes`, `received_bytes`, `expected_sha256`, `assembled_blob_id`, `expires_at` — **БЕЗ несуществующих `owner_ref`/`sha256`/`size_bytes`!**).
       - Проверяет: `tenant_id === $activeTenantUuid`, доверенную привязку `drive_id` к целевому Drive/профилю (через `v_drives.tenant_id` и `v_drives.profile === $driveProfile`), соответствие **`created_by`** авторизованному актору/сервису, неистёкший `expires_at > now()` (истёкший `staged_upload_id` на первом выполнении ОБЯЗАН возвращать строго неретраибельный **`WireException(ErrorCode::Invalid, [['pointer' => '/payload/staged_upload_id', 'reason' => 'files.staged_upload_expired']])`** = HTTP **`422`**, `code: 'invalid'`, `retryable: false`, `outcome: 'not_applied'` — **НИКОГДА HTTP `410`**, т.к. `ErrorCode::forHttpStatus(410)` в Wire классифицируется как ретраибельный `Unavailable`! Audit A4 #19), `status === 'assembled'` и `received_bytes === total_size_bytes`.
       - **Авторитетный digest вычисляется сервером на собранных байтах** при `ContentStore::stage()` / `BlobStore::commitStaged()` (клиентский `v_upload_sessions.expected_sha256` никогда не принимается на веру без серверного пересчёта!); серверный `sha256` сверяется с `payload.expected_sha256`.
       - При ретрае незакоммиченной команды с тем же `operation_id` и тем же `staged_upload_id` ранее собранный/просканированный `blob_id` идемпотентно переиспользуется.
   - Вызывает `ContentStore::stage($stream)` → `ClamAvContentScanner::scan()` (fail-closed!) → `BlobStore::commitStaged($staged, BlobScope::tenant($tenantUuid), 'files_cas')` (с шифрованием DEK).
   - Пишет компактную durable staging-запись `att_document_staging(caller_service, operation_id, input_hash, blob_id, sha256, size_bytes, scanner_key, scanner_version, scanned_at, expires_at)` (отдельной короткой автокоммит-транзакцией). При сбое после этой точки повтор с тем же `(caller, operation_id, input_hash)` переиспользует уже просканированный `blob_id`; невостребованные объекты убираются `vaulter:blobs:gc` после `orphan_grace_hours`.
3. **Фаза 3 — `$handler(OperationRequest): HandlerResult` (ВНУТРИ короткой SQL-транзакции `PostgresIdempotencyRegistry::runCommand()` — НОЛЬ сети, НОЛЬ ClamAV, НОЛЬ S3!):**
   - Внутри `VaulterDatabase::transaction()` (savepoint): создаёт/находит Drive и `folder_path`, создаёт `v_nodes` + `v_files` + `v_file_revisions` (`keep_forever = true`) + `v_file_revision_blobs`, вызывает `BlobPins::pin($blobId, 'file_revision', $revisionId)`, сохраняет `v_scan_evidence`, рассчитывает `statutory_floor_until` (402-ФЗ ст. 29) и вставляет полную строку в `att_legal_holds` (включая `document_category`, `reporting_year`, `created_at`, `updated_at` в едином порядке блокировок `T -> N -> F -> R -> H`).
   - `WireKernel` автоматически вызывает `PostgresIdempotencyRegistry::remember()` в той же SQL-транзакции (**ручная вставка в `att_wire_commands` строго запрещена!**).

### 7.3 Совместимость с реальным SPI `Billium\Documents\Contracts\DocumentStorage` и граница тестов `P3.4` vs `P5.2` (Audit A2 #31–#33; Audit B2 #12, #13; Audit B3 #8)
Первый потребитель `files.documents.uploads.init` и `files.documents.store_immutable` — `Billing\Infrastructure\Billium\Documents\VaulterDocumentStorageAdapter` в `apps/commerce` — реализует точные upstream DTO `Billium`:
- `StoreRenderBlob(sellerRef, environment, uploadKey, contentType, bytes, outputDigest, ?retentionPinnedUntil)`:
  - Метаданные документа (`billingAccountRef`, `legalDocumentRef`, `documentType`, `reportingYear`, `documentNumber`, стабильный `operationId`) сохраняются Billing в локальной проекции по `(sellerRef, environment, uploadKey)` **до** вызова `DocumentStorage::store()`.
  - Собирает запрос **строго по закрытой схеме `files.documents.store_immutable`**: `drive_profile: 'billing_legal_docs'`, `folder_path`, `filename`, `content_type`, `document_category` (`invoice|act|upd|credit_note|correction`), `reporting_year` (`int`), `legal_hold: {reason: 'statutory_accounting_402fz', requested_until}`, плоский string-only `properties`, плюс `oneOf`:
    - для `strlen($bytes) <= 15_728_640` → inline `content_base64` + `expected_sha256`;
    - для `strlen($bytes) > 15_728_640` (до `500 MiB`) → вызывает выделенную Vaulter-операцию **`files.documents.uploads.init`** (`POST /internal/v1/document-uploads/init`), заливает чанки по `upload_chunk_url`, завершает сессию по `complete_url` (`v_upload_sessions.status = 'assembled'`), сохраняет и передаёт точный `staged_upload_id` (`v_upload_sessions.upload_id`, переиспользуемый при retry!) + `expected_sha256` (**НИКОГДА не обращается к legacy `files.uploads.create` на `att_uploads` с лимитом 32 MiB!**).
  - Вызов идёт исключительно через `Edufy\Wire\Client\WireClient::call(operationId: 'files.documents.store_immutable', payload: ..., context: ...)` (вне SQL-транзакции, P-3!).
- **Сохранение составной неизменяемой ссылки в `StoredBlob`:**
  - `VaulterDocumentStorageAdapter::store()` возвращает `StoredBlob(blobRef: "vaulter:{$nodeId}:{$revisionId}:{$blobRef}", ...)` — сохраняя точные `node_id`, `revision_id` и `blob_ref`!
  - `VaulterDocumentStorageAdapter::issueReadGrant()` разбирает все три компонента из `ReadBlobGrantRequest::$blobRef`, вызывает `files.documents.issue_read_grant` с точными `node_id`, `revision_id`, `blob_ref`, `actor_id`, `ttl_seconds` (`1..300`), `purpose` и читает **`data.result.stream_url`** в `TemporaryBlobGrant` (гарантируя чтение старой ревизии после появления новой!).
- **Разделение тестов по зависимостям (Audit A2 #33):**
  - В **`P3.4`** (`apps/files`, где `billium` НЕ установлен): контрактный и интеграционный тест всех **8** операций через fixture Wire-клиент (валидирующий реальную JSON-схему, полный цикл `files.documents.uploads.init` → `store_immutable` → replay после `expires_at`, и `stream_url` на зашифрованном PDF под ролью `files_runtime`).
  - В **`P5.2`** (`apps/commerce`, где установлен `axiomasoft/billium`): полный интеграционный тест с реальными DTO `StoreRenderBlob`/`StoredBlob`/`ReadBlobGrantRequest`/`TemporaryBlobGrant` против `files.documents.{uploads.init,store_immutable,issue_read_grant,verify_integrity}`!
