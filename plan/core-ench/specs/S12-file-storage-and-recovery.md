# S12: Канонический Byte Store, Потоковые Скачивания (`X-Accel-Redirect`), S3-ready Контракт и Верификация Восстановления

> **Применяется к задачам:** `T06` (унификация `FilesDisk` и `FileBytePurge`), `T23` (потоковая выдача и Nginx `X-Accel-Redirect` без 32 MiB в PHP RAM), `T29` (`Files/config/storage.php`, `ConditionalFileWrite`, окно GC > PITR, `files:verify-recovery`)
> **Реальные исходники (`6503d7ba6`):**
> - `modules/files/Files/src/Contracts/FileBytes.php:8-17`
> - `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php:13-71` (`Storage::build(['driver' => 'local', 'root' => storage_path('app/files'), 'throw' => true])` `L65-69`)
> - `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php:15-74` (использует чужой `$this->storage->disk($file->disk)` `L53-56`)
> - `modules/files/Files/src/Application/Uploads/AcceptBytes.php:17-109` (`'disk' => 'files'` `L76`, `MAX_BYTES = 32 * 1024 * 1024` в `CreateUpload.php:16`)
> - `modules/files/Files/src/Application/Downloads/ServeReceipt.php:14-46` (читает весь файл в PHP `string` `L43`)
> - `modules/files/Files/src/Presentation/Http/DownloadBytesController.php:15-44` (`new Response($bytes, 200, ...)` `L42`)
> - `modules/files/Files/src/FilesServiceProvider.php:51-182` (`FileBytes` → `FilesDisk` `L55`)
> - `modules/files/Files/src/Domain/Models/File.php:46-121` (`att_files`: `disk`, `storage_key`, `sha256`, `size_bytes`, `mime`, `bytes_purged_at`, `retention_hold_reason`, `retention_hold_until`)
> - `modules/files/Files/src/Domain/Detectors/OrphanFilesDetector.php:11-24`
> - `modules/files/Files/tests/Feature/FileLifecycleTest.php:42-86` (`Storage::fake('testing')`)

---

## Часть I. Канонический Byte Store: Унификация `FilesDisk` и `FileBytePurge` (`T06`)

### 1.1. Дефект рассинхронизации хранилищ

В текущем коде (`6503d7ba6`):
1. `AcceptBytes.php:54,76` сохраняет байты через `FileBytes` (`FilesDisk::put($key, $bytes)` → `storage_path('app/files')`) и записывает в `att_files.disk = 'files'`.
2. `ServeReceipt.php:43` читает байты через `FileBytes` (`FilesDisk::get($key)` → `storage_path('app/files')`).
3. **`FileBytePurge.php:53-55`** обращается в обход `FileBytes` к `Illuminate\Contracts\Filesystem\Factory::disk($file->disk)`:
   - для `disk = 'files'` диск не сконфигурирован в `filesystems.disks` (ошибка), либо указывает на другой корень (`storage/app/private`), отличный от `storage_path('app/files')`!
   - в результате физические байты на `FilesDisk` **не удаляются**, либо purge ложно проставляет `bytes_purged_at` при оставшемся объекте!
4. `FilesDisk::delete()` (`L28-34`) тихо возвращает `void` при невалидном ключе (`! $this->insideRoot($key)`) и не подтверждает удаление.

### 1.2. Контракт `Files\Contracts\FileBytes` и реализация `FilesDisk`

1. В `modules/files/Files/src/Contracts/FileBytes.php` сохранить совместимость сигнатур и зафиксировать **семантику fail-closed**:
   - `put(string $key, string $bytes): void` — проверяет `assertInsideRoot($key)`, пишет объект, бросает исключение при сбое IO.
   - `get(string $key): string` — проверяет `assertInsideRoot($key)`, читает объект, бросает исключение если объект отсутствует (никогда не возвращает `null`/`''` молча).
   - `delete(string $key): void` — **проверяет `assertInsideRoot($key)`** (безопасный отказ `InvalidArgumentException` при попытке traversal вместо тихого `return`!), если объект существует — удаляет через `$disk->delete($key)`; если драйвер вернул `false` ИЛИ после удаления `$disk->exists($key)` всё ещё `true` → `throw new RuntimeException("Failed to delete file bytes for key: {$key}")`.
   - `exists(string $key): bool` — возвращает `false` для невалидного ключа или отсутствующего объекта.
   - `diskName(): string` — возвращает каноническое имя диска (по умолчанию `'files'`).
2. В `FilesDisk.php`:
   - `FilesDisk::CANONICAL_DISK = 'files'`.
   - Проверять не только `insideRoot($key)`, но и защиту от symlink escape при локальном диске (если путь существует и `is_link($fullPath)` → отказ).
   - При `get($key)` если `$disk->get($key)` вернул `null` → `throw new RuntimeException('File bytes not found.')`.

### 1.3. Унификация `FileBytePurge`

В `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`:
1. Внедрить `FileBytes` в конструктор:
   ```php
   public function __construct(
       private FileRetentionLock $lock,
       private FileBytes $bytes,
       private ?Factory $legacyStorage = null,
   ) {}
   ```
   > **Совместимость с `FileLifecycleTest.php:42-86`:** `FileFactory` в старых тестах создаёт записи с `'disk' => 'testing'` и пишет в `Storage::fake('testing')`.
   > - Для канонического диска `$file->disk === $this->bytes->diskName()` (т.е. `'files'`) **всегда** используется `$this->bytes` (единый `FileBytes` / `FilesDisk`, тот же объект, что пишут `AcceptBytes` и читает `ServeReceipt`!).
   > - Для не-канонического диска (напр. `'testing'` в legacy-тестах): используется `$this->legacyStorage?->disk($file->disk)` (если `$legacyStorage === null` → `throw new RuntimeException("Unsupported non-canonical file disk: {$file->disk}")`).
2. **Жёсткие инварианты purge (fail-closed):**
   - Сохранить **все** существующие проверки `retention_hold_reason` (`investigation`, `academic_archive`, `legal_hold`, `unknown_hold`) и `retention_hold_until > $at` под `lockForUpdate()` внутри TX1.
   - Физическое удаление выполняется **строго вне SQL-транзакции** (как сейчас в `L53-56`), под `$this->lock->duringPurge(...)`.
   - После `$this->bytes->delete($file->storage_key)` обязательно перепроверить `$this->bytes->exists($file->storage_key)`: если объект всё ещё существует или `delete()` бросил исключение → **НИКОГДА не устанавливать `bytes_purged_at`** (исключение пробрасывается, строка `att_files` остаётся с `bytes_purged_at = NULL`, tombstone не подтверждён!).
   - Только после подтверждённого отсутствия байтов в TX2 ставится `bytes_purged_at = $at`, при этом сама строка `att_files` (tombstone) **сохраняется**!
   - Повторный проход `purge()` не обращается к хранилищу для строк с `bytes_purged_at IS NOT NULL`.

### 1.4. Обязательные тесты `CanonicalBytePurgeTest.php` (`T06`)

Файл: `modules/files/Files/tests/Feature/CanonicalBytePurgeTest.php`:
1. **End-to-end `AcceptBytes -> ServeReceipt -> FileBytePurge`:** загрузить реальный файл через `AcceptBytes` (`disk = 'files'`, физический файл в `storage/app/files/versions/<uuid>`) → убедиться, что `FilesDisk::exists()` = `true` → сдвинуть `created_at` за горизонт retention → выполнить `FileBytePurge::purge()` → физический файл **удалён** из `storage/app/files/versions/<uuid>`, `FilesDisk::exists()` = `false`, `att_files.bytes_purged_at` заполнен, строка tombstone сохранена, повторный `ServeReceipt` бросает `DownloadDenied`.
2. **Ошибка хранилища НЕ подтверждает purge:** подменить `FileBytes` фейком, бросающим `RuntimeException` (или не удаляющим файл при `delete()`) → `purge()` бросает `RuntimeException`, `att_files.bytes_purged_at` остаётся **`NULL`**!
3. **Legal hold защищает физические байты на `FilesDisk`:** файл с `retention_hold_reason = 'legal_hold'` или `retention_hold_until > $at` остаётся на `FilesDisk`, `bytes_purged_at === NULL`.
4. **Защита от path traversal в `FilesDisk::delete('../escape')`:** бросает `InvalidArgumentException` (проверяется в `FilesDiskBoundaryTest.php`).

---

## Часть II. Потоковая Выдача и Nginx `X-Accel-Redirect` (`T23`)

### 2.1. Почему текущая реализация опасна для памяти

`CreateUpload::MAX_BYTES = 32 * 1024 * 1024` (32 MiB). Сейчас `ServeReceipt.php:43` вызывает `$this->disk->get($file->storage_key)` (копирует 32 MiB в PHP `string`), а `DownloadBytesController.php:42` передаёт эту строку в `new Response($bytes, 200, ...)`. При `PHP_MEMORY_LIMIT=128M` (бюджет `files-http` из `resource-budgets.json`) и 2 конкурентных скачиваниях PHP-FPM воркер упирается в лимит памяти и получает OOM/500.

### 2.2. Новые контракты `ReadableFileBytes` и `AuthorizedDownload`

1. **`modules/files/Files/src/Contracts/ReadableFileBytes.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace Files\Contracts;

   /**
    * Потоковое чтение и описание физического расположения объекта для X-Accel-Redirect.
    * Ключи и пути никогда не возвращаются клиенту напрямую.
    */
   interface ReadableFileBytes extends FileBytes
   {
       /**
        * Открывает read-only PHP stream resource без буферизации всего объекта в RAM.
        *
        * @return resource
        */
       public function readStream(string $key);

       /**
        * Возвращает внутренний относительный путь относительно корня локального диска
        * (например 'versions/<uuid>') для Nginx X-Accel-Redirect, либо null для remote/S3 драйверов.
        */
       public function localAccelPath(string $key): ?string;
   }
   ```
   - `FilesDisk` реализует `ReadableFileBytes` (и привязывается в `FilesServiceProvider` к обоим интерфейсам: `FileBytes::class` и `ReadableFileBytes::class`, желательно как один singleton/alias, чтобы подмена в тестах работала единообразно).
   - `FilesDisk::readStream(string $key)`: проверяет `assertInsideRoot($key)`, открывает `$stream = $this->disk()->readStream($key)`, если `! is_resource($stream)` → `throw new RuntimeException('Cannot open file byte stream.')`.
   - `FilesDisk::localAccelPath(string $key)`: если драйвер `'local'`, проверяет `assertInsideRoot($key)`, проверяет отсутствие symlinks (`realpath` внутри корня) и возвращает нормализованный относительный ключ (например `'versions/'.$uuid`). Для драйвера `'s3'` (и любых non-local) возвращает `null`.

2. **`modules/files/Files/src/Application/Downloads/AuthorizedDownload.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace Files\Application\Downloads;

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

3. **Обновление `ServeReceipt.php`:**
   - Ввести основной потоковый метод `authorizeForDelivery(string $receiptId, string $callerService, ?string $principal): AuthorizedDownload`:
     - Выполняет **все** текущие проверки (`DownloadReceipt` существует, `caller_service` совпадает, `$this->actors->accountId($principal) === $receipt->actor_account_id`, внутри `$this->scopes->run(...)` — `File` существует, `$file->bytes_purged_at === null`, `$this->authorization->receiptStillValid($receipt, $file, $principal)`, `$this->disk->exists($file->storage_key)`).
     - Возвращает `AuthorizedDownload` (НИКАКОГО чтения байтов в строку!).
   - Метод `openStream(AuthorizedDownload $download)` возвращает `resource` через `ReadableFileBytes::readStream($download->storageKey)`.
   - **Обратная совместимость:** если существующие тесты вызывают `ServeReceipt::execute(...)`, оставить `execute()` как тонкую обёртку над `authorizeForDelivery()` + чтение из потока (или пометить `@deprecated`, не ломая существующие callers), тогда как `DownloadBytesController` переходит исключительно на `authorizeForDelivery()`!

### 2.3. `DownloadBytesController.php`: Два режима доставки (`X-Accel-Redirect` vs `StreamedResponse`)

В `modules/files/Files/src/Presentation/Http/DownloadBytesController.php`:
- Сигнатура `__invoke(Request $request, string $receipt): Symfony\Component\HttpFoundation\Response` (базовый Symfony `Response`, чтобы возвращать как `Response`, так и `StreamedResponse`).
- **Строгая авторизация ДО любого заголовка/стрима (`L24-40`):**
  1. `$caller = $this->credentials->authenticate(...)` → `401`
  2. `! $caller->may('files.downloads.authorize')` → `403`
  3. `$download = $this->receipts->authorizeForDelivery($receipt, $caller->service, $principal)` → при `DownloadDenied` вернуть `403` без `X-Accel-Redirect`!
- **Никогда не принимать пути от клиента:** `$download->localAccelPath` вычисляется исключительно из верифицированной записи `att_files.storage_key` в БД.
- **Выбор транспорта доставки:**
  - **Ветка A — Local Nginx `X-Accel-Redirect`** (когда `config('files.storage.accel_redirect', false) === true` И `$download->localAccelPath !== null`):
    ```php
    $encoded = implode('/', array_map('rawurlencode', explode('/', $download->localAccelPath)));
    $prefix = rtrim((string) config('files.storage.accel_prefix', '/_internal_files'), '/');

    return new Response('', 200, [
        'Content-Type' => 'application/octet-stream',
        'Content-Length' => (string) $download->sizeBytes,
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Accel-Redirect' => $prefix.'/'.$encoded,
        'X-Accel-Buffering' => 'no',
    ]);
    ```
    > **Важно:** `Content-Type: application/octet-stream` сохраняется как в текущем `DownloadBytesController.php:42` (чтобы не сломать `UploadProtocolTest` и предотвратить XSS при открытии загруженных файлов).
  - **Ветка B — Потоковый `StreamedResponse`** (для S3/remote драйверов, локальной разработки без Nginx и тестов):
    ```php
    $stream = $this->receipts->openStream($download);

    return new StreamedResponse(static function () use ($stream): void {
        try {
            $out = fopen('php://output', 'wb');
            if (is_resource($out)) {
                stream_copy_to_stream($stream, $out);
                fclose($out);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }, 200, [
        'Content-Type' => 'application/octet-stream',
        'Content-Length' => (string) $download->sizeBytes,
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'X-Accel-Buffering' => 'no',
    ]);
    ```
    `stream_copy_to_stream()` копирует блоками по ~8 KiB в C — потребление PHP RAM остаётся `O(1)` (~64 KiB) даже на файле размером 32 MiB!

### 2.4. Конфигурация `docker/nginx/files-internal.conf` и `docker/app.Dockerfile`

Создать `docker/nginx/files-internal.conf`:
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
В `docker/app.Dockerfile` (в стадии `runtime` при `SERVICE=files`, либо в отдельном `RUN if [ "${SERVICE}" = "files" ]; then ... fi` с `nginx -t`):
- Скопировать `docker/nginx/files-internal.conf` в `/etc/nginx/edufy-snippets/files-internal.conf` и `/etc/nginx/server-opts.d/90-files-internal.conf`, подключить `include /etc/nginx/edufy-snippets/files-internal.conf;` в `/etc/nginx/conf.d/default.conf`, и выполнить `nginx -t`!
- В `files-http` (через env/config): `FILES_X_ACCEL_REDIRECT=true` (в `config/storage.php` default читает `env('FILES_X_ACCEL_REDIRECT', false)`).

### 2.5. Тест `DownloadStreamingTest.php` (`T23`)

Файл: `modules/files/Files/tests/Feature/DownloadStreamingTest.php`:
1. **Отсутствие буферизации 32 MiB (или большого файла ≥ 4 MiB в быстром тесте) в PHP RAM:** загрузить файл, скачать через `DownloadBytesController` в режиме `StreamedResponse`, проверить `Content-Length`, точное совпадение `sha256` потока, `Cache-Control: private, no-store`, и что `memory_get_peak_usage()` не вырос пропорционально размеру файла (а также проверить, что `FilesDisk::get()` НЕ вызывается при `StreamedResponse` — используется `readStream()`!).
2. **Режим `X-Accel-Redirect`:** при `config(['files.storage.accel_redirect' => true])` авторизованный запрос возвращает `200`, пустое тело `''`, `X-Accel-Redirect: /_internal_files/versions/<uuid>`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`.
3. **Отказ авторизации до redirect:** невалидный `Authorization` (`401`), нет права `files.downloads.authorize` (`403`), истёкший/чужой receipt (`403`), удалённые байты (`403`) — никогда не содержат `X-Accel-Redirect`.
4. **Несовместимость с remote драйвером:** когда `localAccelPath()` возвращает `null` (имитация S3), контроллер автоматически использует `StreamedResponse` даже при `accel_redirect = true`.

---

## Часть III. Конфигурируемый `Files/config/storage.php`, `ConditionalFileWrite` (S3-ready), Окно GC > PITR и `files:verify-recovery` (`T29`)

> **Важно (D01):** задача `T29` делает `Files` **S3-ready на уровне контракта и конфигурации**, но **НЕ** утверждает, что S3 уже развёрнут в продакшне. Дефолтный драйвер остаётся `local` (`storage_path('app/files')`); переключение на S3 остаётся строго trigger-gated (`plan/core-ench/inventory/baseline.json`).

### 3.1. Конфигурация `modules/files/Files/config/storage.php`

Создать `modules/files/Files/config/storage.php` и подключить в `FilesServiceProvider::register()` через `$this->mergeConfigFrom(dirname(__DIR__).'/config/storage.php', 'files.storage');`:

```php
<?php

declare(strict_types=1);

return [
    // 'local' (текущий production default, ADR D01) или 's3' (trigger-gated, требует league/flysystem-aws-s3-v3).
    'driver' => env('FILES_STORAGE_DRIVER', 'local'),
    'disk' => env('FILES_STORAGE_DISK', 'files'),
    'local_root' => env('FILES_STORAGE_LOCAL_ROOT', storage_path('app/files')),

    // Nginx X-Accel-Redirect доступен только для driver === 'local' в files-http.
    'accel_redirect' => filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN),
    'accel_prefix' => env('FILES_X_ACCEL_PREFIX', '/_internal_files'),

    // Параметры S3-ready драйвера (неактивны при driver=local).
    's3' => [
        'bucket' => env('FILES_S3_BUCKET'),
        'region' => env('FILES_S3_REGION'),
        'endpoint' => env('FILES_S3_ENDPOINT'),
        'prefix' => env('FILES_S3_PREFIX', 'files'),
        'use_path_style_endpoint' => filter_var(env('FILES_S3_PATH_STYLE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Политика окна восстановления (append-only GC horizon):
    // GC_retention_hours ОБЯЗАН быть строго больше PITR_window_hours + 48h!
    'pitr_window_hours' => (int) env('FILES_PITR_WINDOW_HOURS', 168),       // 7 дней по умолчанию
    'gc_safety_margin_hours' => (int) env('FILES_GC_SAFETY_MARGIN_HOURS', 48), // минимум +48ч сверх PITR
    'gc_retention_hours' => (int) env('FILES_GC_RETENTION_HOURS', 240),     // 10 дней > 168 + 48 = 216ч
];
```

#### Обязательная проверка окна GC в `FileBytePurge` и `FilesServiceProvider`
- Вычисляется минимальный безопасный горизонт:
  `minGcHours = pitr_window_hours + gc_safety_margin_hours` (с жёстким нижним порогом `gc_safety_margin_hours >= 48`).
- Если `gc_retention_hours <= pitr_window_hours + 48` (нарушение инварианта `GC_retention > PITR_window + 48h`) → **fail-closed `LogicException`** в `FileBytePurge` до любого удаления байтов!
- **Append-only защита от преждевременного удаления:** `FileBytePurge::purge(CarbonImmutable $at, int $days = 730)` дополнительно проверяет, что ни один файл не может быть физически удалён раньше `$at->subHours($gcRetentionHours)` (т.е. эффективная граница `effectiveCutoff = min($at->subDays($days), $at->subHours($gcRetentionHours))`). Даже если кто-то передаст `days = 0` или `days = 1`, физические байты внутри окна PITR + 48h защищены от удаления, что гарантирует 100% консистентность после Point-In-Time Recovery PostgreSQL!

### 3.2. S3-ready контракт `ConditionalFileWrite` и `ConditionalWriteResult`

1. **`modules/files/Files/src/Contracts/ConditionalWriteResult.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace Files\Contracts;

   /**
    * Исход условной записи иммутабельного объекта (семантика HTTP/S3 If-None-Match: "*").
    */
   enum ConditionalWriteResult: string
   {
       /** Объект создан впервые (HTTP 200/201). */
       case Stored = 'stored';

       /** Объект уже существовал с тем же ожидаемым SHA-256 (HTTP 412 Precondition Failed + совпадение digest). */
       case AlreadyExists412 = 'already_exists_412';

       /** Объект уже существовал, но с ДРУГИМ содержимым / нарушением иммутабельности (HTTP 409 Conflict). */
       case Conflict409 = 'conflict_409';
   }
   ```

2. **`modules/files/Files/src/Contracts/ConditionalFileWrite.php`:**
   ```php
   <?php

   declare(strict_types=1);

   namespace Files\Contracts;

   /**
    * Иммутабельная запись с семантикой If-None-Match: "*" (локальный O_CREAT|O_EXCL и S3 PutObject IfNoneMatch).
    */
   interface ConditionalFileWrite
   {
       public function putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult;
   }
   ```

3. **Реализация `ConditionalFileWrite` в `FilesDisk.php` (для `driver = 'local'`):**
   - Проверяет `assertInsideRoot($key)` и `hash_equals($expectedSha256, hash('sha256', $bytes))` (иначе `InvalidArgumentException`).
   - Пишет байты во временный файл в том же каталоге и делает атомарный `link($tmp, $target)` (либо `fopen($target, 'xb')` с `O_CREAT | O_EXCL` + `fsync` + `fclose`, предварительно убедившись в отсутствии symlinks):
     - Если создание прошло успешно → `ConditionalWriteResult::Stored`.
     - Если `$target` уже существует → потоково вычисляет `hash_file('sha256', $target)`:
       - совпадает с `$expectedSha256` → `ConditionalWriteResult::AlreadyExists412` (идемпотентный ретрай, существующие байты **НЕ** перезаписываются!);
       - не совпадает → `ConditionalWriteResult::Conflict409` (существующий объект **НЕ** перезаписывается!).
   - Зарегистрировать в `FilesServiceProvider`: `$this->app->bind(Contracts\ConditionalFileWrite::class, Infrastructure\Storage\FilesDisk::class);`.

### 3.3. Read-Only верификация восстановления `files:verify-recovery` (`VerifyFileRecovery` + `VerifyRecoveryCommand`)

1. **`modules/files/Files/src/Application/Recovery/VerifyFileRecovery.php`:**
   - **СТРОГО READ-ONLY:** никогда не создаёт, не модифицирует и не удаляет ни строки БД, ни физические файлы на диске!
   - Проверяет все активные (не-tombstoned) записи `att_files` (`WHERE bytes_purged_at IS NULL`, батчами через `orderBy('id')->lazyById(200)`):
     1. Наличие объекта в `FileBytes::exists($file->storage_key)`.
     2. Совпадение размера и **потокового SHA-256** (читать через `ReadableFileBytes::readStream($file->storage_key)` + `hash_init('sha256')` / `hash_update_stream($ctx, $stream)` / `hash_final($ctx)` — без загрузки файла целиком в RAM!).
     3. Проверка отсутствия невалидных/пустых `sha256` у активных файлов.
   - Дополнительно проверяет и отчитывается о корректности конфигурации окна `GC_retention > PITR_window + 48h` (без изменения данных) и числе orphan-кандидатов через `OrphanFilesDetector` (только информационный счётчик, без удаления!).
   - Возвращает структурированный отчёт:
     ```php
     [
         'checked' => int,
         'ok' => int,
         'missing_bytes' => list<string>,   // file IDs
         'sha256_mismatch' => list<string>, // file IDs
         'size_mismatch' => list<string>,   // file IDs
         'gc_window_valid' => bool,
         'pitr_window_hours' => int,
         'gc_retention_hours' => int,
         'orphan_count' => int,
     ]
     ```
2. **`modules/files/Files/src/Presentation/Console/VerifyRecoveryCommand.php`:**
   - Signature: `files:verify-recovery {--json : Emit machine-readable JSON report}`
   - Зарегистрировать команду в `FilesServiceProvider::boot()` (внутри `if ($this->app->runningInConsole())`).
   - Exit code: `self::SUCCESS` (0) **только** если `missing_bytes === [] && sha256_mismatch === [] && size_mismatch === [] && gc_window_valid === true`; иначе `self::FAILURE` (1).
   - Задокументировать процедуру в `docs/operations/runbooks/files-recovery.md` (с явной пометкой, что текущий production storage — локальный volume `files_storage`, а S3 — trigger-gated будущий этап).

### 3.4. Обязательные тесты `FileRecoveryVerificationTest.php` (`T29`)

Файл: `modules/files/Files/tests/Feature/FileRecoveryVerificationTest.php`:
1. **Успешная верификация:** несколько активных файлов на `FilesDisk` + 1 tombstoned файл (`bytes_purged_at != null`, байтов на диске нет) → `files:verify-recovery` возвращает exit code `0`, `checked` включает только активные, tombstoned не считается ошибкой.
2. **Обнаружение отсутствующих байтов (`missing_bytes`):** удалить физический файл с диска у активной записи → `files:verify-recovery` возвращает exit code `1`, ID файла в `missing_bytes`, никаких мутаций БД/диска не происходит.
3. **Обнаружение битого SHA-256 (`sha256_mismatch`):** подменить байты физического файла на диске → `files:verify-recovery` возвращает exit code `1`, ID файла в `sha256_mismatch`, байты на диске НЕ удаляются и НЕ перезаписываются!
4. **Проверка `ConditionalFileWrite::putIfAbsent`:**
   - первая запись → `ConditionalWriteResult::Stored`;
   - повторная запись с тем же содержимым/SHA-256 → `ConditionalWriteResult::AlreadyExists412`;
   - попытка перезаписи тем же ключом с другим содержимым → `ConditionalWriteResult::Conflict409`, исходные байты на диске не изменились!
5. **Инвариант `GC_retention > PITR_window + 48h`:** при `gc_retention_hours <= pitr_window_hours + 48` `FileBytePurge::purge()` бросает `LogicException`, а `files:verify-recovery` сообщает `gc_window_valid = false` и выходит с кодом `1`.

---

## Чеклист ловушек ревьюера (`S12`)

- [ ] `T06`: `FileBytePurge` удаляет объекты `disk = 'files'` строго через `FileBytes` (`FilesDisk`), а не через несовпадающий `Storage::disk('files')`.
- [ ] `T06`: При ошибке удаления или если `exists()` после `delete()` всё ещё `true`, `att_files.bytes_purged_at` остаётся `NULL` (tombstone не подтверждается).
- [ ] `T06`: `FileLifecycleTest` (`disk = 'testing'`) и новый `CanonicalBytePurgeTest` (`disk = 'files'`) оба зелёные.
- [ ] `T23`: `DownloadBytesController` не вызывает `FilesDisk::get()` и не буферизирует 32 MiB в PHP-строку; используется либо `X-Accel-Redirect`, либо `StreamedResponse` + `stream_copy_to_stream()`.
- [ ] `T23`: В `docker/nginx/files-internal.conf` используется `location ^~ /_internal_files/` с `internal;`, `Cache-Control "private, no-store" always;` и `disable_symlinks`.
- [ ] `T23`: Авторизация (`credentials->authenticate`, `may('files.downloads.authorize')`, `ServeReceipt::authorizeForDelivery`) выполняется строго ДО выставления `X-Accel-Redirect`, и путь берётся только из БД (`att_files.storage_key`), никогда из параметров клиента.
- [ ] `T29`: `Files/config/storage.php` оставляет `local` как production default (не утверждает, что S3 уже развёрнут), но реализует `ConditionalFileWrite` (`Stored | AlreadyExists412 | Conflict409`) без перезаписи существующего ключа.
- [ ] `T29`: `GC_retention > PITR_window + 48h` принудительно проверяется и в `FileBytePurge`, и в `files:verify-recovery`.
- [ ] `T29`: `files:verify-recovery` считает SHA-256 потоково (`hash_update_stream`) и строго read-only (никогда не удаляет и не правит байты или строки БД).
