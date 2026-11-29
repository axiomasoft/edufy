---
id: T29
slug: files-recovery-window-and-storage-contract
wave: 7
kind: source
depends_on: [T25]
specs: [S00, S12]
audits: [FILES]
evidence: plan/core-ench/evidence/T29.json
log_dir: storage/hybrid/modernization/T29
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T29: Конфигурируемый `FilesDisk`, интерфейс `ConditionalFileWrite` (S3-ready), окно `GC > PITR + 48h` и `files:verify-recovery`

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (снимок `6503d7ba675645364dd5475f927e4c42a0a94125`)
1. В `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php:63-70` параметры хранилища жёстко захардкожены (`'driver' => 'local'`, `'root' => storage_path('app/files')`); отсутствует единый конфигурационный файл `modules/files/Files/config/storage.php` для управления драйвером (`local` по умолчанию, S3-ready параметры под trigger-gate ADR `D01`), префиксом `X-Accel-Redirect` и горизонтом PITR/GC.
2. Отсутствует контракт условной иммутабельной записи (`If-None-Match: "*"` / `O_CREAT | O_EXCL`), позволяющий различать первичное сохранение (`Stored`), идемпотентный повтор с тем же SHA-256 (`AlreadyExists412`) и конфликт содержимого (`Conflict409`) без перезаписи существующего объекта.
3. В `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php:19-73` отсутствует жёсткий инвариант `GC_retention_hours > PITR_window_hours + 48h`: при передаче малого `$days` (например `days = 0` или `1`) физические байты могут быть удалены внутри окна PostgreSQL PITR, из-за чего восстановление БД на точку времени приведёт к битым/отсутствующим файлам.
4. Отсутствует read-only CLI-команда `files:verify-recovery` для потоковой проверки целостности (существования, размера и SHA-256) всех активных записей `att_files` после восстановления БД/диска, а также операционный runbook `docs/operations/runbooks/files-recovery.md`.

### Цель задачи
1. Создать `modules/files/Files/config/storage.php` (с `driver = 'local'` как production default по `D01`, параметрами S3-ready и политикой окна `GC_retention > PITR_window + 48h`) и подключить его в `FilesServiceProvider` (`files.storage`).
2. Создать контракты `Files\Contracts\ConditionalFileWrite` и `Files\Contracts\ConditionalWriteResult` (`Stored | AlreadyExists412 | Conflict409`) и реализовать их в `FilesDisk` с атомарным созданием без перезаписи (`O_CREAT | O_EXCL` / временный файл + `link`) и проверкой отсутствия symlinks.
3. Усилить `FileBytePurge` fail-closed проверкой `gc_retention_hours > pitr_window_hours + 48` (`LogicException`) и append-only защитой `effectiveCutoff = min($at->subDays($days), $at->subHours($gcRetentionHours))`.
4. Реализовать строго read-only `VerifyFileRecovery` + консольную команду `files:verify-recovery {--json}` с потоковым `hash_update_stream`, написать `FileRecoveryVerificationTest.php` и runbook `docs/operations/runbooks/files-recovery.md`.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T25` (Wave 6) завершён (`plan/core-ench/evidence/T25.json` имеет `status === "done"`), включая `T06` (унифицированный `FilesDisk` + `FileBytePurge`) и `T23` (`ReadableFileBytes::readStream()` + `localAccelPath()`).

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5.
2. `plan/core-ench/specs/S12-file-storage-and-recovery.md` — Часть III (`3.1` `config/storage.php` и инвариант `GC > PITR + 48h`, `3.2` `ConditionalFileWrite` / `ConditionalWriteResult`, `3.3` `VerifyFileRecovery` и `VerifyRecoveryCommand`, `3.4` `FileRecoveryVerificationTest`) и чеклист ловушек ревьюера.
3. `plan/core-ench/decisions.md` — `D01` (локальный диск остаётся production default; S3 — строго trigger-gated).
4. Файл `read_scope`:
   - `modules/files/Files/src/Domain/Detectors/OrphanFilesDetector.php` (`L1-24`)
5. Изменяемые файлы:
   - `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`
   - `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`
   - `modules/files/Files/src/FilesServiceProvider.php`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`
- `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`
- `modules/files/Files/src/FilesServiceProvider.php`

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `modules/files/Files/config/storage.php`
- `modules/files/Files/src/Contracts/ConditionalFileWrite.php`
- `modules/files/Files/src/Contracts/ConditionalWriteResult.php`
- `modules/files/Files/src/Presentation/Console/VerifyRecoveryCommand.php`
- `modules/files/Files/src/Application/Recovery/VerifyFileRecovery.php`
- `modules/files/Files/tests/Feature/FileRecoveryVerificationTest.php`
- `docs/operations/runbooks/files-recovery.md`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T29.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `modules/files/Files/src/Domain/Detectors/OrphanFilesDetector.php`

### Не трогать / Out-of-Scope
- `modules/files/Files/composer.json` и `apps/files/composer.lock` (не устанавливать `league/flysystem-aws-s3-v3`; S3 остаётся trigger-gated).
- `modules/files/Files/src/Contracts/FileBytes.php`, `ReadableFileBytes.php`, `ServeReceipt.php`, `DownloadBytesController.php` (уже завершены в `T06`/`T23`).
- `modules/files/Files/src/Domain/Detectors/OrphanFilesDetector.php` (только чтение).
- `docker/app.Dockerfile`, `docker/nginx/files-internal.conf`, `compose.prod.yaml`.
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `modules/files/Files/config/storage.php`
Создать конфигурационный файл точно по `S12` §3.1:
- `driver` (`env('FILES_STORAGE_DRIVER', 'local')`) — production default строго `'local'` (`D01`).
- `disk` (`env('FILES_STORAGE_DISK', 'files')`).
- `local_root` (`env('FILES_STORAGE_LOCAL_ROOT', storage_path('app/files'))`).
- `accel_redirect` (`filter_var(env('FILES_X_ACCEL_REDIRECT', false), FILTER_VALIDATE_BOOLEAN)`).
- `accel_prefix` (`env('FILES_X_ACCEL_PREFIX', '/_internal_files')`).
- `s3` (`bucket`, `region`, `endpoint`, `prefix`, `use_path_style_endpoint`) — неактивны при `driver === 'local'`.
- Политика окна восстановления:
  - `pitr_window_hours` (default `168` — 7 дней),
  - `gc_safety_margin_hours` (default `48` — минимум `+48h`),
  - `gc_retention_hours` (default `240` — 10 дней, строго `> 168 + 48 = 216`).

### Шаг 2. Создать `ConditionalWriteResult` и `ConditionalFileWrite`
1. `modules/files/Files/src/Contracts/ConditionalWriteResult.php`:
   - `enum ConditionalWriteResult: string` с тремя значениями из `S12` §3.2:
     - `case Stored = 'stored';`
     - `case AlreadyExists412 = 'already_exists_412';`
     - `case Conflict409 = 'conflict_409';`
2. `modules/files/Files/src/Contracts/ConditionalFileWrite.php`:
   - `interface ConditionalFileWrite` с методом:
     `public function putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult;`

### Шаг 3. Сделать `FilesDisk` конфигурируемым и реализовать `ConditionalFileWrite`
В `modules/files/Files/src/Infrastructure/Storage/FilesDisk.php`:
1. Добавить `ConditionalFileWrite` в `implements` (рядом с `ReadableFileBytes` / `FileBytes` из `T06`/`T23`).
2. Читать конфигурацию из `config('files.storage.*')` (с безопасными fallback-дефолтами `'local'`, `'files'`, `storage_path('app/files')`):
   - `diskName()` возвращает `(string) config('files.storage.disk', self::CANONICAL_DISK)`.
   - `driver()`: возвращает `(string) config('files.storage.driver', 'local')`.
   - `localRoot()`: возвращает `(string) config('files.storage.local_root', storage_path('app/files'))`.
   - `disk()`:
     - для `driver === 'local'`: `Storage::build(['driver' => 'local', 'root' => $this->localRoot(), 'throw' => true])`;
     - для `driver === 's3'`: строит S3-конфиг из `config('files.storage.s3')` с `'throw' => true` (если пакет AWS S3 драйвера не установлен — fail-closed `RuntimeException` с понятным сообщением о trigger-gated S3);
     - для неизвестного драйвера — `InvalidArgumentException`.
   - `localAccelPath(string $key)`: возвращает `null` при `driver !== 'local'`; для `local` сохраняет проверку `assertInsideRoot`, отсутствия symlinks и `realpath` внутри `localRoot()`.
3. Реализовать `putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult`:
   - Проверить `$this->assertInsideRoot($key)`.
   - Нормализовать/проверить `$expectedSha256`: должен быть 64-hex и `hash_equals(strtolower($expectedSha256), hash('sha256', $bytes))`, иначе `throw new InvalidArgumentException('Expected SHA-256 does not match payload bytes.')`.
   - Для `driver === 'local'`:
     - Вычислить абсолютный путь `$target = rtrim($this->localRoot(), '/').'/'.$key`, создать родительский каталог `dirname($target)` при отсутствии (`0755`, рекурсивно), убедиться что ни один сегмент/файл не является symlink (`! is_link($target)`).
     - Записать `$bytes` во временный файл в `dirname($target)` (`tempnam(dirname($target), '.tmp-')`), выполнить `fsync` + `fclose`, затем атомарно вызвать `@link($tmp, $target)` и удалить `$tmp` в `finally`:
       - если `link()` вернул `true` → вернуть `ConditionalWriteResult::Stored`;
       - если `$target` уже существует (`is_file($target)` и `! is_link($target)`) → потоково вычислить `$existing = hash_file('sha256', $target)`:
         - если `is_string($existing) && hash_equals(strtolower($expectedSha256), $existing)` → `ConditionalWriteResult::AlreadyExists412`;
         - иначе → `ConditionalWriteResult::Conflict409` (существующий файл **не** перезаписывается и **не** удаляется!).
       - если произошла иная ошибка ФС → `throw new RuntimeException(...)`.
   - Для `driver === 's3'`: реализовать через `put` с условным заголовком `IfNoneMatch => '*'` (или явный fail-closed если драйвер недоступен).

### Шаг 4. Усилить `FileBytePurge` проверкой окна `GC_retention > PITR_window + 48h`
В `modules/files/Files/src/Infrastructure/Lifecycle/FileBytePurge.php`:
1. В начале `purge(CarbonImmutable $at, int $days = 730): RetentionResult` (ДО любого обращения к БД/диску):
   - Прочитать из `config('files.storage')`:
     - `$pitrHours = (int) config('files.storage.pitr_window_hours', 168);`
     - `$marginHours = (int) config('files.storage.gc_safety_margin_hours', 48);`
     - `$gcRetentionHours = (int) config('files.storage.gc_retention_hours', 240);`
   - Проверить строгий инвариант (`S12` §3.1):
     ```php
     $requiredMargin = max(48, $marginHours);
     if ($pitrHours < 0 || $marginHours < 48 || $gcRetentionHours <= ($pitrHours + $requiredMargin)) {
         throw new LogicException(sprintf(
             'Invalid files GC recovery window: gc_retention_hours (%d) must be strictly greater than pitr_window_hours (%d) + %d.',
             $gcRetentionHours,
             $pitrHours,
             $requiredMargin,
         ));
     }
     ```
2. Вычислить эффективный cutoff:
   ```php
   $requestedCutoff = $at->subDays($days);
   $gcCutoff = $at->subHours($gcRetentionHours);
   $effectiveCutoff = $requestedCutoff->lessThan($gcCutoff) ? $requestedCutoff : $gcCutoff;
   ```
   Использовать `$effectiveCutoff` как в выборке кандидатов (`where('created_at', '<', $effectiveCutoff)`), так и в повторной проверке под `lockForUpdate()` внутри TX1 (`if ($file->created_at >= $effectiveCutoff) { return 'retention'; }`).
   - Внимание к совместимости с `FileLifecycleTest.php` и `CanonicalBytePurgeTest.php`: с дефолтами `pitr = 168`, `margin = 48`, `gc_retention = 240` (10 дней), все старые тесты, сдвигающие `created_at` на 730+ дней, пройдут без изменений; а попытка вызвать `purge($at, days: 1)` для свежего файла внутри 240-часового окна не удалит его раньше горизонта PITR + 48h!

### Шаг 5. Реализовать `VerifyFileRecovery` и `VerifyRecoveryCommand`
1. Создать `modules/files/Files/src/Application/Recovery/VerifyFileRecovery.php`:
   - Зависимости: `ReadableFileBytes $bytes`, `OrphanFilesDetector $orphans`.
   - **СТРОГО READ-ONLY:** ни одного `INSERT`, `UPDATE`, `DELETE`, `put`, `delete` или записи на диск!
   - Метод `verify(?CarbonImmutable $at = null): array`:
     - Проверить конфигурацию окна `GC_retention > PITR_window + 48h`:
       `$pitrHours`, `$marginHours`, `$gcRetentionHours`, `$gcWindowValid = ($pitrHours >= 0 && $marginHours >= 48 && $gcRetentionHours > ($pitrHours + max(48, $marginHours)))`.
     - Обойти все активные записи `File::query()->whereNull('bytes_purged_at')->orderBy('id')->lazyById(200)`:
       - Увеличить `$checked++`.
       - Если `! $this->bytes->exists($file->storage_key)` → добавить `(string) $file->id` в `$missingBytes` и `continue`.
       - Открыть поток `$stream = $this->bytes->readStream($file->storage_key)` (в `try ... finally { if (is_resource($stream)) { fclose($stream); } }`):
         - Инициализировать `$ctx = hash_init('sha256')`, считать байты кусками (например `fread($stream, 65536)` с подсчётом `$actualSize += strlen($chunk)` и `hash_update($ctx, $chunk)` — так одновременно за 1 потоковый проход без загрузки файла в RAM вычисляются и `$actualSize`, и `$actualSha256 = hash_final($ctx)`!).
       - Сравнить `$actualSize` с `(int) $file->size_bytes` → при расхождении добавить `$file->id` в `$sizeMismatch`.
       - Проверить валидность `(string) $file->sha256` (непустой 64-hex) и `hash_equals(strtolower((string) $file->sha256), $actualSha256)` → при расхождении добавить `$file->id` в `$sha256Mismatch`.
       - Если оба совпали → `$ok++`.
     - Подсчитать `$orphanCount = count($this->orphans->idsOlderThan(($at ?? CarbonImmutable::now('UTC'))->subHours($gcRetentionHours)))` (информационно, без удаления!).
     - Вернуть массив точно со структурой из `S12` §3.3 (`checked`, `ok`, `missing_bytes`, `sha256_mismatch`, `size_mismatch`, `gc_window_valid`, `pitr_window_hours`, `gc_retention_hours`, `orphan_count`).
2. Создать `modules/files/Files/src/Presentation/Console/VerifyRecoveryCommand.php`:
   - `protected $signature = 'files:verify-recovery {--json : Emit machine-readable JSON report}';`
   - `protected $description = 'Read-only verification of active file bytes, streaming SHA-256 digests, and GC > PITR+48h recovery window.';`
   - Вызывает `$report = $verify->verify();`.
   - При `--json` печатает `json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)`.
   - Иначе печатает краткую человекочитаемую сводку (`checked`, `ok`, `missing_bytes`, `sha256_mismatch`, `size_mismatch`, `gc_window_valid`, `orphan_count`).
   - Возвращает `self::SUCCESS` (`0`) **только** если `$report['missing_bytes'] === [] && $report['sha256_mismatch'] === [] && $report['size_mismatch'] === [] && $report['gc_window_valid'] === true`; иначе `self::FAILURE` (`1`).

### Шаг 6. Подключить конфигурацию, `ConditionalFileWrite` и команду в `FilesServiceProvider.php`
В `modules/files/Files/src/FilesServiceProvider.php`:
1. В `register()`:
   - Добавить `$this->mergeConfigFrom(dirname(__DIR__).'/config/storage.php', 'files.storage');`.
   - Зарегистрировать `$this->app->bind(Contracts\ConditionalFileWrite::class, Infrastructure\Storage\FilesDisk::class);` (рядом с `FileBytes` и `ReadableFileBytes`).
2. В `boot()`:
   - Внутри `if ($this->app->runningInConsole())` зарегистрировать `Presentation\Console\VerifyRecoveryCommand::class` в `$this->commands([...])`.

### Шаг 7. Создать runbook `docs/operations/runbooks/files-recovery.md`
Задокументировать:
- Текущую топологию хранения (локальный volume `files_storage` / `driver = local` как production default по `D01`; S3 — trigger-gated будущий этап, не развёрнут в текущей конфигурации).
- Инвариант окна восстановления `GC_retention_hours > PITR_window_hours + 48h` (дефолты `240h > 168h + 48h`) и почему преждевременный GC нарушает PostgreSQL PITR.
- Пошаговую процедуру проверки после PITR/восстановления тома с помощью `php artisan files:verify-recovery --json` в контейнере сервиса `files` (акцент: команда строго read-only, exit code `0` vs `1`, интерпретация `missing_bytes`, `sha256_mismatch`, `size_mismatch`, `gc_window_valid`).

### Шаг 8. Создать тест `modules/files/Files/tests/Feature/FileRecoveryVerificationTest.php`
Реализовать все 5 сценариев из `S12` §3.4:
1. **Успешная верификация:** несколько активных файлов на `FilesDisk` + 1 tombstoned файл (`bytes_purged_at != null`, без байтов на диске) → `files:verify-recovery --json` завершается с exit code `0`, `checked` включает только активные, `ok === checked`, `missing_bytes === []`, `sha256_mismatch === []`, `size_mismatch === []`, `gc_window_valid === true`.
2. **Обнаружение отсутствующих байтов (`missing_bytes`):** удалить физический файл у активной записи → exit code `1`, ID файла в `missing_bytes`, строка БД `att_files` не изменена (`bytes_purged_at` остался `NULL`).
3. **Обнаружение битого SHA-256 (`sha256_mismatch`):** подменить содержимое файла на диске байтами той же длины → exit code `1`, ID файла в `sha256_mismatch`, файл на диске и запись БД не изменены и не удалены (строго read-only!).
4. **Проверка `ConditionalFileWrite::putIfAbsent()`:**
   - первая запись → `ConditionalWriteResult::Stored`;
   - повторная запись тем же ключом с тем же содержимым/SHA-256 → `ConditionalWriteResult::AlreadyExists412`;
   - попытка перезаписи тем же ключом с другим содержимым/SHA-256 → `ConditionalWriteResult::Conflict409`, исходные байты на диске не изменились!
5. **Инвариант `GC_retention > PITR_window + 48h`:**
   - при `config(['files.storage.pitr_window_hours' => 168, 'files.storage.gc_retention_hours' => 216])` (равенство, не строго больше!) `FileBytePurge::purge()` бросает `LogicException` до удаления, а `files:verify-recovery --json` возвращает `gc_window_valid === false` и exit code `1`;
   - при валидном окне (`240 > 168 + 48`) попытка `FileBytePurge::purge($now, days: 1)` на файле возрастом 48 часов не удаляет его (защищён `effectiveCutoff`).

### Шаг 9. Записать `plan/core-ench/evidence/T29.json`
Собрать квитанцию по схеме `S00` §2; при добавлении новой консольной команды и контрактов указать дельту для барьера `T33` в `canonical_metadata_deltas` (`workspace manifest --write`, `workspace check`).

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- `modules/files/Files/tests/Unit/FilesDiskBoundaryTest.php`
- `modules/files/Files/tests/Feature/FileLifecycleTest.php`
- `modules/files/Files/tests/Feature/CanonicalBytePurgeTest.php`
- `modules/files/Files/tests/Feature/DownloadStreamingTest.php`
- `modules/files/Files/tests/Feature/UploadProtocolTest.php`

### Намеренно обновляется
- Существующие тест-файлы не модифицируются; вся новая верификация сосредоточена в новом `modules/files/Files/tests/Feature/FileRecoveryVerificationTest.php`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T29

# 1. Новые интеграционные тесты восстановления, ConditionalFileWrite и GC > PITR+48h
tools/bin/suite files Files integration --filter=FileRecoveryVerificationTest \
  2>&1 | tee storage/hybrid/modernization/T29/file-recovery-verification.log

# 2. Регрессия unit и feature/integration тестов Files
tools/bin/suite files Files unit \
  2>&1 | tee storage/hybrid/modernization/T29/files-unit.log
tools/bin/suite files Files integration --filter='FileLifecycleTest|CanonicalBytePurgeTest|DownloadStreamingTest|UploadProtocolTest' \
  2>&1 | tee storage/hybrid/modernization/T29/files-regression.log

# 3. Проверка write_scope и квитанции доказательств
php tools/bin/plan-check --verify-diff T29 \
  2>&1 | tee storage/hybrid/modernization/T29/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T29 \
  2>&1 | tee storage/hybrid/modernization/T29/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`.
- `FileRecoveryVerificationTest` подтверждает read-only `files:verify-recovery`, все 3 исхода `ConditionalWriteResult` и fail-closed инвариант `GC_retention > PITR_window + 48h`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `config('files.storage.driver')` по умолчанию `'local'`, `local_root` по умолчанию `storage_path('app/files')` — поведение существующих развёртываний не меняется.
  - Дефолты `pitr_window_hours = 168`, `gc_safety_margin_hours = 48`, `gc_retention_hours = 240` автоматически удовлетворяют `240 > 216`.
- **Безопасный откат:**
  - Нет миграций БД и нет изменений Wire/HTTP контрактов; откат коммита `T29` полностью безопасен.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T29.json` (`reviewer_traps_verified`):

- [ ] `modules/files/Files/config/storage.php` оставляет `'local'` production-дефолтом и нигде в коде или `docs/operations/runbooks/files-recovery.md` не утверждается, что S3 уже развёрнут в продакшне.
- [ ] `FilesDisk::putIfAbsent()` реализует атомарную запись без перезаписи существующего файла и возвращает строго `Stored`, `AlreadyExists412` (при совпадении SHA-256) или `Conflict409` (при расхождении SHA-256, без мутации существующего файла).
- [ ] `FileBytePurge::purge()` fail-closed бросает `LogicException` при `gc_retention_hours <= pitr_window_hours + 48` (или `gc_safety_margin_hours < 48`) и применяет `effectiveCutoff = min($at->subDays($days), $at->subHours($gcRetentionHours))`.
- [ ] `VerifyFileRecovery` считает размер и SHA-256 **потоково** через `ReadableFileBytes::readStream()` (без `FilesDisk::get()` / буферизации целиком в RAM) и строго read-only (0 мутаций БД и диска).
- [ ] `files:verify-recovery` возвращает exit code `0` только при нулевых `missing_bytes`, `sha256_mismatch`, `size_mismatch` и `gc_window_valid === true`; tombstoned-файлы (`bytes_purged_at IS NOT NULL`) не считаются ошибкой.
- [ ] `git diff --name-only` строго внутри `write_scope` `T29` (не затронуты `composer.json` и `GEN`-файлы).
