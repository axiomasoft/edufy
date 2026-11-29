---
id: T23
slug: files-streaming-downloads
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S12]
audits: [FILES]
evidence: plan/core-ench/evidence/T23.json
log_dir: storage/hybrid/modernization/T23
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T23: Потоковая выдача и `X-Accel-Redirect` для `Files` `ServeReceipt` без буферизации 32 MiB в RAM

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` скачивание файлов в модуле `Files` буферизирует всё содержимое объекта целиком в PHP-память:

1. **`ServeReceipt::execute()` читает до 32 MiB в PHP `string`:**
   - В `modules/files/Files/src/Application/Downloads/ServeReceipt.php:43` вызывается `$this->disk->get($file->storage_key)` при максимальном размере файла `CreateUpload::MAX_BYTES = 32 * 1024 * 1024` (32 MiB).
2. **`DownloadBytesController::__invoke()` копирует PHP `string` в `Illuminate\Http\Response`:**
   - В `modules/files/Files/src/Presentation/Http/DownloadBytesController.php:42` возвращается `new Response($bytes, 200, ['Content-Type' => 'application/octet-stream'])` без `Cache-Control: private, no-store`, без `X-Content-Type-Options: nosniff`, без потоковой отдачи и без `X-Accel-Redirect`.
   - При бюджете `files-http` `PHP_MEMORY_LIMIT=128M` 2 одновременных скачивания 32 MiB файлов приводят к исчерпанию памяти PHP-FPM воркера (OOM / HTTP 500) и блокировке воркера на время отдачи медленному клиенту.
3. **Отсутствие внутренней Nginx-локации с модификатором `^~`:**
   - В `docker/nginx/default.conf:42-46` существует regex-правило `location ~* \.(jpg|jpeg|png|gif|ico|css|js|svg|woff|woff2|ttf|eot)$` с заголовком `Cache-Control: public, immutable`. Без `location ^~ /_internal_files/` с директивой `internal;` любой внутренний редирект на файл с таким расширением может быть перехвачен regex-локацией.

**Цель задачи:** ввести потоковый контракт `ReadableFileBytes` и DTO `AuthorizedDownload`, реализовать `readStream()` и `localAccelPath()` в `FilesDisk`, перевести `ServeReceipt` и `DownloadBytesController` на два режима доставки без буферизации (Nginx `X-Accel-Redirect` для локального диска в `files-http` и `StreamedResponse` с `stream_copy_to_stream()` для remote/S3 и локальной разработки/тестов), добавить `docker/nginx/files-internal.conf` в `docker/app.Dockerfile`, и закрепить инварианты в `DownloadStreamingTest`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T06` (Wave 1) и барьер `T08` завершены: `FilesDisk` уже является каноническим byte store с fail-closed проверками `assertInsideRoot()` и защитой от symlink escape.
- Задача `T13` (Wave 3) и барьер `T17` завершены: `tools/bin/image` уже копирует `docker/nginx/` в изолированный build context `$ctx`, поэтому `docker/nginx/files-internal.conf` будет доступен для `COPY` в `docker/app.Dockerfile`.

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S12-file-storage-and-recovery.md` — Часть II (`§2.1`–`§2.5`: `ReadableFileBytes`, `AuthorizedDownload`, `ServeReceipt`, `DownloadBytesController`, `docker/nginx/files-internal.conf`, `docker/app.Dockerfile`, `DownloadStreamingTest`), чеклист ловушек ревьюера для `T23`.
3. Обязательный файл `read_scope`:
   - `docker/nginx/default.conf`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `modules/files/Files/src/Application/Downloads/ServeReceipt.php`
- `modules/files/Files/src/Presentation/Http/DownloadBytesController.php`
- `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`
- `modules/files/Files/src/FilesServiceProvider.php`
- `docker/app.Dockerfile`

### Разрешено создавать (`create`)
- `modules/files/Files/src/Contracts/ReadableFileBytes.php`
- `modules/files/Files/src/Application/Downloads/AuthorizedDownload.php`
- `modules/files/Files/tests/Feature/DownloadStreamingTest.php`
- `docker/nginx/files-internal.conf`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T23.json`

### Только для чтения (`read_scope`)
- `docker/nginx/default.conf`

### Не трогать / Out-of-Scope
- **НЕ создавать** `modules/files/Files/config/storage.php` и `ConditionalFileWrite` / `VerifyFileRecovery` (относятся к `T29`, Wave 7; в `T23` конфиг-ключи `files.storage.accel_redirect` и `files.storage.accel_prefix` читаются через `config('files.storage.accel_redirect', filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN))` и `config('files.storage.accel_prefix', '/_internal_files')`).
- **НЕ изменять** `docker/nginx/default.conf` (он в `read_scope`; `files-internal.conf` подключается в `docker/app.Dockerfile` только для `SERVICE=files`).
- **НЕ изменять** `tools/bin/compose-prod` (занят параллельной задачей `T21` в Wave 5!).
- **НЕ изменять** `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php` и `modules/files/Files/src/Contracts/FileBytes.php` (завершено в `T06`, дальнейшее обновление в `T29`).
- **НЕ изменять** `modules/identity/Identity/` (отдача `/documentation/` через `X-Accel-Redirect` относится к `T43`).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `modules/files/Files/src/Contracts/ReadableFileBytes.php`
Строго по `S12` §2.2:
- `interface ReadableFileBytes extends FileBytes`
- Методы:
  - `public function readStream(string $key);` (`@return resource` — открывает read-only PHP stream resource без буферизации всего объекта в RAM).
  - `public function localAccelPath(string $key): ?string;` (возвращает нормализованный относительный путь относительно корня локального диска, например `'versions/<uuid>'`, для Nginx `X-Accel-Redirect`, либо `null` для remote/S3 драйверов).

### Шаг 2. Создать `modules/files/Files/src/Application/Downloads/AuthorizedDownload.php`
Строго по `S12` §2.2:
```php
final readonly class AuthorizedDownload
{
    public function __construct(
        public string $fileId,
        public string $storageKey,
        public string $mime,
        public int $sizeBytes,
        public ?string $sha256,
        public ?string $localAccelPath,
    ) {}
}
```

### Шаг 3. Реализовать `ReadableFileBytes` в `FilesDisk.php` и зарегистрировать в `FilesServiceProvider.php`
1. В `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`:
   - Указать `implements ReadableFileBytes` (так как `ReadableFileBytes extends FileBytes`, полная обратная совместимость с `FileBytes`).
   - `readStream(string $key)`:
     - Вызвать `assertInsideRoot($key)` и проверку отсутствия symlink escape (как в `T06`).
     - Открыть `$stream = $this->disk()->readStream($key)`.
     - Если `! is_resource($stream)` → `throw new RuntimeException('Cannot open file byte stream.')`.
     - Вернуть `$stream`.
   - `localAccelPath(string $key): ?string`:
     - Проверить, что используется локальный драйвер (если remote/non-local — вернуть `null`).
     - Вызвать `assertInsideRoot($key)` (никаких `..`, `\0`, ведущих `/`, `\\`).
     - Проверить, что физический файл существует, не является symlink (`! is_link($fullPath)`), и `realpath($fullPath)` строго внутри `realpath($root)` (fail-closed — при нарушении бросать `InvalidArgumentException` или вернуть `null`, не позволяя обойти `alias`!).
     - Вернуть нормализованный относительный ключ (например `'versions/'.$uuid`).
2. В `modules/files/Files/src/FilesServiceProvider.php`:
   - Зарегистрировать `FilesDisk` и привязать `ReadableFileBytes::class` к `FilesDisk::class` (и сохранить привязку `FileBytes::class` → `FilesDisk::class`, обеспечив, чтобы при подмене `FileBytes::class` в тестах или при разрешении обоих контрактов работа была согласованной).

### Шаг 4. Обновить `modules/files/Files/src/Application/Downloads/ServeReceipt.php`
1. В конструкторе оставить совместимость с существующими тестами (принимать `FileBytes $disk`, проверяя `instanceof ReadableFileBytes` в `openStream()` / `localAccelPath()`, либо `ReadableFileBytes|FileBytes $disk`, чтобы существующие unit-тесты с моком `FileBytes` не сломались).
2. Добавить основной потоковый метод `authorizeForDelivery(string $receiptId, string $callerService, ?string $principal): AuthorizedDownload`:
   - Выполнить **100% существующих проверок** (`L25-41`):
     - `DownloadReceipt::query()->find($receiptId)` существует и `$receipt->caller_service === $callerService`;
     - `$this->actors->accountId($principal) === $receipt->actor_account_id`;
     - внутри `$this->scopes->run($receipt->scope_type, $receipt->scope_id, ...)`:
       - `File::query()->find($receipt->file_version_id)` существует;
       - `$file->bytes_purged_at === null` (иначе `throw new DownloadDenied('revoked')`);
       - `$this->authorization->receiptStillValid($receipt, $file, $principal)`;
       - `$this->disk->exists($file->storage_key)` (иначе `throw new DownloadDenied('revoked')`).
   - Вычислить `$localAccelPath = $this->disk instanceof ReadableFileBytes ? $this->disk->localAccelPath($file->storage_key) : null`.
   - Вернуть `new AuthorizedDownload(fileId: (string) $file->id, storageKey: (string) $file->storage_key, mime: (string) $file->mime, sizeBytes: (int) $file->size_bytes, sha256: $file->sha256 === null ? null : (string) $file->sha256, localAccelPath: $localAccelPath)` — **без чтения байтов в RAM!**
3. Добавить метод `openStream(AuthorizedDownload $download)` (`@return resource`):
   - Если `$this->disk instanceof ReadableFileBytes` → вернуть `$this->disk->readStream($download->storageKey)`.
   - Иначе (только fallback для старых фейков `FileBytes` в unit-тестах) → открыть `php://temp` и записать `$this->disk->get($download->storageKey)` + `rewind()`.
4. Сохранить метод `execute(string $receiptId, string $callerService, ?string $principal): string` как тонкую обратно-совместимую обёртку поверх `authorizeForDelivery()` + `openStream()` (`stream_get_contents()` + `fclose()` в `finally`), чтобы существующие callers `ServeReceipt::execute()` не сломались, в то время как `DownloadBytesController` переходит исключительно на `authorizeForDelivery()`.

### Шаг 5. Перевести `modules/files/Files/src/Presentation/Http/DownloadBytesController.php` на `X-Accel-Redirect` и `StreamedResponse`
1. Изменить возвращаемый тип `__invoke(Request $request, string $receipt): \Symfony\Component\HttpFoundation\Response` (чтобы поддерживать и `Illuminate\Http\Response`, и `Symfony\Component\HttpFoundation\StreamedResponse`).
2. **Строгая авторизация ДО любого заголовка или стрима:**
   - `$caller = $this->credentials->authenticate($request->header('Authorization'))` → при `null` вернуть `401` с `Cache-Control: private, no-store` (без `X-Accel-Redirect`).
   - `! $caller->may('files.downloads.authorize')` → `403` с `Cache-Control: private, no-store` (без `X-Accel-Redirect`).
   - `$download = $this->receipts->authorizeForDelivery($receipt, $caller->service, $principal)` → при `DownloadDenied` вернуть `403` с `Cache-Control: private, no-store` (без `X-Accel-Redirect`).
3. **Ветка A — Nginx `X-Accel-Redirect`:**
   - Условие: `$accelEnabled === true` (где `$accelEnabled = (bool) config('files.storage.accel_redirect', filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN))`) И `$download->localAccelPath !== null`.
   - Сформировать `$encoded = implode('/', array_map('rawurlencode', explode('/', $download->localAccelPath)))` и `$prefix = rtrim((string) config('files.storage.accel_prefix', '/_internal_files'), '/')`.
   - Вернуть `new Response('', 200, [...])` с заголовками:
     - `'Content-Type' => 'application/octet-stream'`
     - `'Content-Length' => (string) $download->sizeBytes`
     - `'Cache-Control' => 'private, no-store'`
     - `'X-Content-Type-Options' => 'nosniff'`
     - `'X-Accel-Redirect' => $prefix . '/' . $encoded`
     - `'X-Accel-Buffering' => 'no'`
4. **Ветка B — Потоковый `StreamedResponse`:**
   - Открыть `$stream = $this->receipts->openStream($download)` до возврата `StreamedResponse` (чтобы ошибка открытия файла не привела к обрыву уже отправленного HTTP 200).
   - Вернуть `new StreamedResponse(...)`, внутри коллбэка выполнить `stream_copy_to_stream($stream, $out)` и закрыть оба ресурса в `finally`.
   - Выставить заголовки: `'Content-Type' => 'application/octet-stream'`, `'Content-Length' => (string) $download->sizeBytes`, `'Cache-Control' => 'private, no-store'`, `'X-Content-Type-Options' => 'nosniff'`, `'X-Accel-Buffering' => 'no'`.

### Шаг 6. Создать `docker/nginx/files-internal.conf` и подключить в `docker/app.Dockerfile`
1. Создать `docker/nginx/files-internal.conf` строго по `S12` §2.4:
   ```nginx
   # Internal-only byte delivery for files-http after DownloadBytesController authorization.
   # ^~ is MANDATORY to prevent regex static location (~* \.(jpg|png|css|js|...)) from
   # intercepting internal file redirects and attaching Cache-Control: public, immutable.
   location ^~ /_internal_files/ {
       internal;
       alias /var/www/html/storage/app/files/;
       default_type application/octet-stream;

       add_header Cache-Control "private, no-store" always;
       add_header X-Content-Type-Options "nosniff" always;
       disable_symlinks on from=/var/www/html/storage/app/files;
   }
   ```
2. В `docker/app.Dockerfile` (в стадии `runtime`, под `USER root`, до `USER www-data`):
   - Скопировать `docker/nginx/files-internal.conf` в `/etc/nginx/edufy-snippets/files-internal.conf` (`--chmod=644`).
   - В `RUN if [ "${SERVICE}" = "files" ]; then ... fi`: подключить `include /etc/nginx/edufy-snippets/files-internal.conf;` в `/etc/nginx/conf.d/default.conf` (и/или `/etc/nginx/server-opts.d/90-files-internal.conf` в зависимости от структуры `serversideup` Nginx-конфига в образе — сверить с `docker/nginx/default.conf`!) и выполнить `nginx -t` на этапе сборки образа, чтобы любая синтаксическая ошибка ловилась немедленно.

### Шаг 7. Создать `modules/files/Files/tests/Feature/DownloadStreamingTest.php`
Реализовать все 4 обязательных группы тестов из `S12` §2.5:
1. **Потоковая выдача без `FilesDisk::get()` и без роста PHP RAM:**
   - Загрузить файл размером ≥ 4 MiB (с вычисленным `sha256`), обернуть `FilesDisk` в шпион/декоратор, который бросает `AssertionFailedError`, если вызван `get()`, и подсчитывает вызовы `readStream()`.
   - Скачать через `DownloadBytesController` в режиме `StreamedResponse` (`files.storage.accel_redirect = false`).
   - Проверить: статус `200`, `Content-Type: application/octet-stream`, `Content-Length` совпадает с размером, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `X-Accel-Redirect` отсутствует, `readStream()` вызван ровно 1 раз, `get()` вызван 0 раз, `sha256` полученного потока совпадает с исходным.
2. **Режим `X-Accel-Redirect`:**
   - При `config(['files.storage.accel_redirect' => true])` авторизованный запрос возвращает `200`, пустое тело `''`, `X-Accel-Redirect: /_internal_files/versions/<uuid>`, `Content-Length`, `Content-Type: application/octet-stream`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `X-Accel-Buffering: no`.
3. **Отказ авторизации до выдачи заголовка:**
   - Невалидный `Authorization` (`401`), отсутствие права `files.downloads.authorize` (`403`), истёкший/чужой `receipt` (`403`), удалённые байты (`bytes_purged_at != null` → `403`) — ни в одном ответе нет `X-Accel-Redirect`, везде `Cache-Control: private, no-store`.
4. **Fallback на `StreamedResponse` для remote/non-local драйвера:**
   - При `config(['files.storage.accel_redirect' => true])` и подмене `ReadableFileBytes`, у которой `localAccelPath()` возвращает `null` (имитация S3), контроллер возвращает `StreamedResponse` с корректным телом и без `X-Accel-Redirect`.

### Шаг 8. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T23.json` записать:
```json
[
  {
    "target_barrier": "T25",
    "kind": "workspace_manifest_and_ast_facts",
    "reason": "Added ReadableFileBytes contract and AuthorizedDownload DTO; bound ReadableFileBytes in FilesServiceProvider",
    "commands": [
      "php tools/bin/workspace manifest --write",
      "php tools/bin/isolation files --emit-ast-facts"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - `modules/files/Files/tests/Feature/UploadProtocolTest.php` (скачивание по-прежнему возвращает `200` с `Content-Type: application/octet-stream` и точными байтами файла).
  - `modules/files/Files/tests/Unit/FilesDiskBoundaryTest.php`, `FileLifecycleTest.php`, `CanonicalBytePurgeTest.php` из `T06`.
- **Намеренно обновляются:**
  - Существующие тесты не изменяются; добавляется новый `modules/files/Files/tests/Feature/DownloadStreamingTest.php`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T23

# 1. Интеграционные тесты потоковой выдачи и протокола загрузки Files
tools/bin/suite files Files integration --filter='DownloadStreamingTest|UploadProtocolTest' \
  2>&1 | tee storage/hybrid/modernization/T23/files-streaming.log

# 2. Регрессия unit-тестов FilesDisk и Files
tools/bin/suite files Files unit \
  2>&1 | tee storage/hybrid/modernization/T23/files-unit.log

# 3. Статическая проверка docker/nginx/files-internal.conf на наличие ^~, internal, private no-store, disable_symlinks
grep -E 'location \^~ /_internal_files/|internal;|Cache-Control "private, no-store" always;|disable_symlinks' docker/nginx/files-internal.conf \
  2>&1 | tee storage/hybrid/modernization/T23/nginx-snippet-check.log

# 4. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T23 \
  2>&1 | tee storage/hybrid/modernization/T23/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T23 \
  2>&1 | tee storage/hybrid/modernization/T23/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`, 0 skipped/incomplete тестов.
- `UploadProtocolTest` полностью зелёный без изменений теста.
- `DownloadStreamingTest` подтверждает потоковое чтение без вызова `FilesDisk::get()`, работу `X-Accel-Redirect`, отказы `401`/`403` без `X-Accel-Redirect` и fallback при `localAccelPath() === null`.

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - По умолчанию `files.storage.accel_redirect` выключен (`false`), поэтому локальная разработка, PHPUnit и окружения без Nginx автоматически работают через `StreamedResponse` с `O(1)` потреблением памяти.
  - Включение `FILES_X_ACCEL_REDIRECT=true` в `files-http` перекладывает передачу байтов на Nginx через `internal` локацию `/_internal_files/`.
  - `ServeReceipt::execute()` сохранён как обёртка для обратной совместимости существующих callers.
- **Безопасный откат:**
  - Мгновенное отключение `X-Accel-Redirect` без деплоя: `FILES_X_ACCEL_REDIRECT=false` (переход на `StreamedResponse`).
  - Полный откат: `git revert` коммита `T23` без DDL-изменений.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T23.json` заполнить `reviewer_traps_verified`:

1. **Отсутствие буферизации 32 MiB в RAM:** `DownloadBytesController` никогда не вызывает `FilesDisk::get()` и `ServeReceipt::execute()`; используется только `authorizeForDelivery()` + `X-Accel-Redirect` или `StreamedResponse` + `stream_copy_to_stream()`.
2. **Обязательный модификатор `^~` в Nginx:** `docker/nginx/files-internal.conf` содержит `location ^~ /_internal_files/`, `internal;`, `Cache-Control "private, no-store" always;`, `X-Content-Type-Options "nosniff" always;` и `disable_symlinks on from=/var/www/html/storage/app/files;`.
3. **Авторизация строго ДО `X-Accel-Redirect` и отсутствие клиентских путей:** проверка `credentials->authenticate`, `may('files.downloads.authorize')` и `ServeReceipt::authorizeForDelivery` выполняется до выставления заголовков; путь в `X-Accel-Redirect` вычисляется исключительно из `att_files.storage_key` в БД и URL-кодируется по сегментам (`rawurlencode`).
4. **Сохранение `Content-Type: application/octet-stream`:** предотвращает XSS при открытии загруженных файлов и сохраняет совместимость с `UploadProtocolTest`.
5. **Безопасный fallback для remote/S3:** при `localAccelPath() === null` контроллер автоматически использует `StreamedResponse` даже при `accel_redirect = true`.
6. **Проверка `nginx -t` при сборке `files` в `docker/app.Dockerfile`:** подключение `files-internal.conf` валидируется на этапе сборки и ограничено `SERVICE=files`.
