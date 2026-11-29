---
id: T06
slug: files-canonical-byte-store
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S12]
audits: [FILES, NEW]
evidence: plan/core-ench/evidence/T06.json
log_dir: storage/hybrid/modernization/T06
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T06: Единый канонический byte store для `FilesDisk` и `FileBytePurge`

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` запись/чтение байтов и их физическое удаление по retention работают против **разных несовпадающих хранилищ** (`S12` Часть I):

1. **Рассинхронизация byte store (`modules/files/Files/src/Infrastructure/Storage/FilesDisk.php:65-69` vs `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php:17,53-56`):**
   - `AcceptBytes.php:54,76` сохраняет байты через `FileBytes` (`FilesDisk` → `Storage::build(['driver' => 'local', 'root' => storage_path('app/files'), 'throw' => true])`) и записывает в `att_files.disk = 'files'`.
   - `ServeReceipt.php:43` читает байты через `FileBytes` (`FilesDisk`).
   - Однако `FileBytePurge.php:17,53-56` внедряет `Illuminate\Contracts\Filesystem\Factory` и вызывает `$this->storage->disk($file->disk)` в обход `FileBytes`! Для канонического диска `'files'` этот диск либо не сконфигурирован в `filesystems.disks` (ошибка), либо указывает на чужой корень, в результате чего физические байты на `storage/app/files` не удаляются или purge ломается.
2. **Тихий возврат в `FilesDisk::delete()` (`FilesDisk.php:28-34`) и отсутствие fail-closed проверки:**
   - При небезопасном ключе (`! $this->insideRoot($key)`) `delete()` тихо возвращает `void` вместо `InvalidArgumentException` (проверялось в `FilesDiskBoundaryTest.php:27`).
   - `delete()` не проверяет возвращаемое значение `$this->disk()->delete($key)` и не перепроверяет `! $this->disk()->exists($key)`.
   - `get()` (`L21-26`) не защищён от `null`-ответа драйвера.
   - Отсутствует защита от symlink escape в `FilesDisk`.

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5.
2. `plan/core-ench/specs/S12-file-storage-and-recovery.md`:
   - `Часть I` (`L18-71`) — дефект рассинхронизации, обновлённый контракт `FileBytes`, `FilesDisk`, унификация `FileBytePurge` с обратной совместимостью для `disk = 'testing'`, требования к `CanonicalBytePurgeTest.php`;
   - `Чеклист ловушек ревьюера` (`L365-375`, пункты `T06`).
3. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `modules/files/Files/src/Infrastructure/Lifecycle/FileRetentionPolicy.php`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`
  - `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`
  - `modules/files/Files/src/Contracts/FileBytes.php`
  - `modules/files/Files/src/FilesServiceProvider.php`
  - `modules/files/Files/tests/Unit/FilesDiskBoundaryTest.php`
  - `modules/files/Files/tests/Feature/FileLifecycleTest.php`
- **`create`:**
  - `modules/files/Files/tests/Feature/CanonicalBytePurgeTest.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T06.json`
- **`read_scope`:**
  - `modules/files/Files/src/Infrastructure/Lifecycle/FileRetentionPolicy.php`

### Не трогать / Out-of-Scope
- Потоковая выдача (`ReadableFileBytes`, `AuthorizedDownload`, `ServeReceipt`, `DownloadBytesController`, `docker/nginx/files-internal.conf`, `docker/app.Dockerfile`) — это задача `T23` (Wave 5).
- Конфиг `modules/files/Files/config/storage.php`, `ConditionalFileWrite`, проверка окна `GC_retention > PITR_window + 48h`, `files:verify-recovery` — это задача `T29` (Wave 7).
- `modules/files/Files/src/Application/Uploads/AcceptBytes.php` и `ServeReceipt.php` — не входят в `write_scope` `T06` (интерфейс `FileBytes` должен сохранить 100% совместимость для них!).
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Зафиксировать fail-closed контракт `modules/files/Files/src/Contracts/FileBytes.php`
Сохранить все существующие методы (`put`, `get`, `delete`, `exists`) и добавить `diskName()`:
```php
public function put(string $key, string $bytes): void;

public function get(string $key): string;

public function delete(string $key): void;

public function exists(string $key): bool;

public function diskName(): string;
```
Задокументировать в PHPDoc:
- `put`, `get`, `delete` обязаны валидировать ключ и бросать `InvalidArgumentException` при попытке path traversal / symlink escape;
- `get` бросает `RuntimeException`, если байты отсутствуют (никогда не возвращает `null` или молча пустую строку);
- `delete` бросает `RuntimeException`, если удаление не удалось или объект всё ещё существует после `delete()`.

### Шаг 2. Усилить `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`
1. Добавить константу `public const string CANONICAL_DISK = 'files';`.
2. Реализовать `public function diskName(): string { return self::CANONICAL_DISK; }`.
3. В `assertInsideRoot(string $key): void`:
   - Проверять `$this->insideRoot($key)` (иначе `throw new InvalidArgumentException('File storage key escapes the files disk.')`).
   - Проверить отсутствие symlink escape на локальном корне `storage_path('app/files')`:
     - Проверить все существующие префиксы пути внутри `$root` и сам целевой путь `$root.'/'.$key`: если `is_link($candidate)` → `throw new InvalidArgumentException('File storage key cannot traverse a symbolic link.')`.
     - Если файл или его родительский каталог уже существует, убедиться через `realpath()`, что реальный путь находится строго внутри `realpath($root)` (если `$root` уже существует на диске).
4. В `put(string $key, string $bytes): void`:
   - Вызвать `$this->assertInsideRoot($key)`.
   - Если `$this->disk()->put($key, $bytes) === false` → `throw new RuntimeException("Failed to write file bytes for key: {$key}")`.
5. В `get(string $key): string`:
   - Вызвать `$this->assertInsideRoot($key)`.
   - `$bytes = $this->disk()->get($key);`
   - Если `! is_string($bytes)` → `throw new RuntimeException("File bytes not found for key: {$key}")`.
   - Вернуть `$bytes`.
6. В `delete(string $key): void`:
   - Вызвать `$this->assertInsideRoot($key)` (больше никакого тихого `return` на небезопасном ключе!).
   - `$disk = $this->disk();`
   - Если `$disk->exists($key)`:
     - `$deleted = $disk->delete($key);`
     - Если `! $deleted || $disk->exists($key)` → `throw new RuntimeException("Failed to delete file bytes for key: {$key}")`.
7. В `exists(string $key): bool`:
   - Если `! $this->insideRoot($key)` → `return false;`.
   - Если целевой путь или префикс — symlink (проверка через helper без исключения) → `return false;`.
   - Вернуть `$this->disk()->exists($key)`.

### Шаг 3. Унифицировать `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`
Обновить конструктор и логику физического удаления строго по `S12` §1.3 (`L43-63`):
1. Конструктор:
   ```php
   public function __construct(
       private FileRetentionLock $lock,
       private FileBytes $bytes,
       private ?Factory $legacyStorage = null,
   ) {}
   ```
2. Сохранить **без изменений** всю логику TX1 под `$this->lock->duringPurge(...)` и `lockForUpdate()`:
   - проверку `bytes_purged_at !== null`, `created_at >= $at->subDays($days)`,
   - защиту удержаний `retention_hold_reason` (`investigation`, `academic_archive`, `legal_hold`, `unknown_hold`) и `retention_hold_until > $at`,
   - выставление `expires_at` при `null`.
3. Физическое удаление (строго **вне** SQL-транзакции, между TX1 и TX2):
   - Если `$file->disk === $this->bytes->diskName()` (канонический диск `'files'`):
     ```php
     $this->bytes->delete($file->storage_key);
     if ($this->bytes->exists($file->storage_key)) {
         throw new RuntimeException('Canonical file byte store failed to delete expired attachment bytes.');
     }
     ```
   - Иначе (не-канонический диск, например `'testing'` в legacy-тестах `FileLifecycleTest`):
     ```php
     if ($this->legacyStorage === null) {
         throw new RuntimeException("Unsupported non-canonical file disk: {$file->disk}");
     }
     $disk = $this->legacyStorage->disk($file->disk);
     if (($disk->exists($file->storage_key) && ! $disk->delete($file->storage_key)) || $disk->exists($file->storage_key)) {
         throw new RuntimeException('Provider failed to delete expired attachment bytes.');
     }
     ```
4. **Инвариант fail-closed:** если `delete()` бросил исключение или `exists()` после `delete()` всё ещё `true`, TX2 **не выполняется**, `att_files.bytes_purged_at` остаётся `NULL`, tombstone не подтверждается, исключение пробрасывается вызывающему.
5. В TX2 (`L57-59`): обновить только `bytes_purged_at = $at`, сохранив саму строку `att_files` (tombstone).

### Шаг 4. Проверить привязки в `modules/files/Files/src/FilesServiceProvider.php`
1. Проверить регистрацию `FileBytes::class` (`L55`) и `FileBytePurge::class` (Laravel автоинжектирует `FileRetentionLock`, `FileBytes`, `Factory`, но явная или проверенная привязка гарантирует, что подмена `app()->instance(FileBytes::class, $fake)` в тестах сразу попадает в `FileBytePurge`!).
2. Если `FileBytePurge` биндится как singleton или через контейнер — убедиться, что он получает `FileBytes` из контейнера (а не `new FilesDisk` мимо контейнера!), чтобы тесты могли подменять `FileBytes` фейком и проверять fail-closed при сбое удаления.

### Шаг 5. Обновить существующие тесты и создать `CanonicalBytePurgeTest.php`
1. **`modules/files/Files/tests/Unit/FilesDiskBoundaryTest.php`:**
   - Строку `L27` (`$disk->delete($key);` вне блока ожидания исключения) **намеренно перенести** внутрь массива проверяемых попыток (`L28-30`), чтобы доказать, что `FilesDisk::delete($unsafeKey)` теперь бросает `InvalidArgumentException` (fail-closed) вместо тихого `return`!
   - Добавить тест на symlink escape (создать временную символическую ссылку внутри `storage_path('app/files')` в `try ... finally`, проверить отказ `InvalidArgumentException` в `get`/`put`/`delete` и `false` в `exists`, удалить symlink в `finally`).
   - Проверить `self::assertSame('files', $disk->diskName())`.
2. **`modules/files/Files/tests/Feature/FileLifecycleTest.php`:**
   - Проверить, что все существующие тесты (`Storage::fake('testing')`) продолжают проходить через `$legacyStorage` (при необходимости проверить, не конструируется ли `FileBytePurge` вручную с 2 аргументами в тесте; если да — обновить аргументы конструктора на `app(FileBytePurge::class)` или `(lock, app(FileBytes::class), app(Factory::class))`).
3. **`modules/files/Files/tests/Feature/CanonicalBytePurgeTest.php` (новый тест, `S12` §1.4):**
   - **Сценарий 1 (End-to-end `AcceptBytes -> ServeReceipt -> FileBytePurge`):**
     - Загрузить файл через `AcceptBytes` (или канонический upload-путь с `disk = 'files'`, физические байты на `FilesDisk` по `storage/app/files/versions/<uuid>`).
     - Проверить `app(FileBytes::class)->exists($file->storage_key) === true` и успешное чтение через `ServeReceipt`.
     - Сдвинуть `created_at` за горизонт retention (`now()->subDays(800)`).
     - Вызвать `app(FileBytePurge::class)->purge(CarbonImmutable::now())`.
     - Проверить: физический файл удалён (`FilesDisk::exists() === false`, `! file_exists(...)`), `att_files.bytes_purged_at !== null`, строка tombstone сохранена, повторный `ServeReceipt` бросает `DownloadDenied`, повторный проход `purge()` не обращается к `FileBytes::delete()`.
   - **Сценарий 2 (Ошибка хранилища НЕ подтверждает purge):**
     - Зарегистрировать в контейнере фейковый `FileBytes` (реализующий `FileBytes` с `diskName() === 'files'`), у которого (а) `delete()` бросает `RuntimeException` и (б) `delete()` не бросает, но `exists()` остаётся `true`.
     - В обоих под-сценариях `FileBytePurge::purge()` бросает `RuntimeException`, а `att_files.bytes_purged_at` остаётся строго `NULL`.
   - **Сценарий 3 (Legal hold / retention_hold_until защищают физические байты на `FilesDisk`):**
     - Создать просроченные файлы с `retention_hold_reason = 'legal_hold'` и с `retention_hold_until = now()->addDays(10)` на каноническом `FilesDisk`.
     - После `purge()` оба файла **остаются** на `FilesDisk` (`exists() === true`) и `bytes_purged_at === null`.

### Шаг 6. Сформировать `plan/core-ench/evidence/T06.json`
`canonical_metadata_deltas`: `[]` (миграции, `composer.json` и HTTP-контракты не изменялись).

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Намеренно обновляется:**
  - `modules/files/Files/tests/Unit/FilesDiskBoundaryTest.php:27` — перенос `$disk->delete($key)` в список операций, обязанных бросать `InvalidArgumentException` (отказ от тихого `return` при path traversal), плюс тест symlink escape и `diskName()`.
  - `modules/files/Files/tests/Feature/FileLifecycleTest.php` — сохранение legacy-тестов на `Storage::fake('testing')` с обновлённым конструктором `FileBytePurge` (если инстанцируется напрямую).
- **Сохраняются без изменений:** все тесты upload/download/hold/visibility в `modules/files/Files/tests/`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T06

tools/bin/suite files Files unit \
  2>&1 | tee storage/hybrid/modernization/T06/files-unit.log

tools/bin/suite files Files integration --filter='FileLifecycleTest|CanonicalBytePurgeTest' \
  2>&1 | tee storage/hybrid/modernization/T06/files-integration.log

php tools/bin/plan-check --verify-evidence T06 \
  2>&1 | tee storage/hybrid/modernization/T06/verify-evidence.log

php tools/bin/plan-check --verify-diff T06 \
  2>&1 | tee storage/hybrid/modernization/T06/verify-diff.log
```

Ожидаемые результаты:
- `tools/bin/suite files Files unit` — `exit 0` (`FilesDiskBoundaryTest` зелёный).
- `tools/bin/suite files Files integration --filter='FileLifecycleTest|CanonicalBytePurgeTest'` — `exit 0` (оба тестовых класса полностью зелёные, `0` skipped).
- `plan-check --verify-evidence T06` и `--verify-diff T06` — `exit 0`.

## 7. Совместимость и безопасный откат

- `FileBytes` сохраняет полную совместимость для `AcceptBytes` и `ServeReceipt`; добавленный метод `diskName(): string` реализуется в `FilesDisk` и во всех тестовых реализациях `FileBytes`.
- `FileBytePurge` сохраняет полную обратную совместимость с историческими/тестовыми дисками (например `'testing'`) через опциональный `$legacyStorage`, переводя канонический `'files'` на единый `FileBytes`.
- Откат: вернуть 6 файлов из `modify` и удалить `CanonicalBytePurgeTest.php`; схема БД не менялась.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T06.json` (`reviewer_traps_verified`):

- [ ] `FileBytePurge` удаляет объекты `disk === 'files'` строго через `FileBytes` (`FilesDisk`), а не через `Storage::disk('files')`.
- [ ] При исключении в `FileBytes::delete()` ИЛИ если `FileBytes::exists()` после `delete()` возвращает `true`, `att_files.bytes_purged_at` остаётся `NULL` (tombstone не подтверждается).
- [ ] Физическое удаление в `FileBytePurge` выполняется строго вне SQL-транзакции (между TX1 и TX2), с сохранением `FileRetentionLock::duringPurge()` и всех проверок `retention_hold_reason` / `retention_hold_until`.
- [ ] `FilesDisk::delete('../escape')` бросает `InvalidArgumentException` (не тихий `return`), а `FilesDisk` защищён от symlink escape.
- [ ] `FileLifecycleTest` (`disk = 'testing'`) и новый `CanonicalBytePurgeTest` (`disk = 'files'`) оба зелёные.
- [ ] Ни один `GEN`-файл не затронут; `plan-check --verify-diff T06` прошёл с `exit 0`.
