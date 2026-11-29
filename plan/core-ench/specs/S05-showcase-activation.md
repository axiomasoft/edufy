# S05: Showcase — Стабильный `activation_operation_id` и Immutable Payload Custody

> **Применяется к задачам:** `T12` (основная)
> **Закрытое решение:** `D07` (`plan/core-ench/decisions.md`)
> **Реальные исходники (`6503d7ba6`):**
> - `modules/public/Showcase/src/Application/Enrollment/ActivateRequest.php:13-56`
> - `modules/public/Showcase/src/Application/ShowcaseWriter.php:161-179, 246-296`
> - `modules/public/Showcase/src/Application/ShowcaseWriteGuard.php:13-52`
> - `modules/public/Showcase/src/Application/Ports/School/EnrollmentService.php:8-19`
> - `modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php:18-66`
> - `modules/public/Showcase/src/Domain/Models/EnrollmentRequest.php:19-55`
> - `modules/public/Showcase/src/ShowcaseServiceProvider.php:45-94`
> - `modules/public/Showcase/database/migrations/2026_09_18_100320_create_pub_enrollment_requests_table.php:15-54`
> - `modules/public/Showcase/tests/Feature/Contours/EnrollmentActivationContourTest.php:1-146`

---

## 1. Проблема снимка `6503d7ba6`

1. В `ActivateRequest::execute()` (`L29-54`):
   - Заявка читается без `lockForUpdate()`, без сохранения custody-идентификатора операции.
   - При каждом вызове `$this->enrollments->activate(...)` (`L40-48`) `HttpEnrollmentService` (`L38-41`) при `$this->context === null` генерирует **новый случайный** `CallContext::uuid()`!
   - `ShowcaseServiceProvider.php:48-50` биндит `new HttpEnrollmentService($this->schoolClient(), $this->app->make(TenantContext::class))` **без** фабрики контекста (`$context = null`).
2. **Последствие при `wire:timeout:unknown`:**
   - Первый запрос ушёл в `school.enrollment.activate` и зафиксировал зачисление в `school`, но оборвался по таймауту (или процесс `public` упал между `activate()` и `finalizeActivation()`).
   - Статус заявки в `public_portal.pub_enrollment_requests` остался `approved`.
   - Повторный вызов `ActivateRequest::execute()` генерирует **другой** `operation_id` → `school` не распознаёт idempotent replay → повторная попытка зачисления или ложный конфликт.
   - Более того, между попытками оператор мог передать другой `studentId` / `educationForm` / `classId`, а без `activation_input_digest` это расхождение не обнаруживалось!

---

## 2. Миграция: `2026_11_30_000500_add_activation_custody.php`

Путь: `modules/public/Showcase/database/migrations/2026_11_30_000500_add_activation_custody.php`

### 2.1. Точный DDL (PostgreSQL 16)

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Showcase\Domain\Models\EnrollmentRequest;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new EnrollmentRequest)->getTable(); // pub_enrollment_requests

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->uuid('activation_operation_id')->nullable();
            $blueprint->char('activation_input_digest', 64)->nullable();
            $blueprint->timestampTz('activation_started_at')->nullable();
        });

        DB::statement(<<<SQL
            CREATE UNIQUE INDEX pub_enrollment_requests_activation_op_uniq
                ON {$table} (activation_operation_id)
                WHERE activation_operation_id IS NOT NULL
        SQL);

        DB::statement(<<<SQL
            ALTER TABLE {$table}
                ADD CONSTRAINT pub_enrollment_requests_activation_custody_pair_chk
                CHECK (
                    (activation_operation_id IS NULL AND activation_input_digest IS NULL AND activation_started_at IS NULL)
                    OR (
                        activation_operation_id IS NOT NULL
                        AND activation_input_digest IS NOT NULL
                        AND activation_input_digest ~ '^[0-9a-f]{64}$'
                        AND activation_started_at IS NOT NULL
                    )
                )
        SQL);
    }

    public function down(): void
    {
        $table = (new EnrollmentRequest)->getTable();

        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS pub_enrollment_requests_activation_custody_pair_chk");
        DB::statement('DROP INDEX IF EXISTS pub_enrollment_requests_activation_op_uniq');

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn([
                'activation_operation_id',
                'activation_input_digest',
                'activation_started_at',
            ]);
        });
    }
};
```

### 2.2. Обновление модели `EnrollmentRequest`

В `modules/public/Showcase/src/Domain/Models/EnrollmentRequest.php`:
- Добавить PHPDoc свойства:
  - `@property string|null $activation_operation_id`
  - `@property string|null $activation_input_digest`
  - `@property CarbonImmutable|null $activation_started_at`
- В `casts()`: добавить `'activation_started_at' => 'immutable_datetime'`.

---

## 3. Трёхфазный протокол активации (TX1 → Network → TX2)

### 3.1. Канонический `activation_input_digest`

Хеш покрывает **весь** бизнес-вход команды `school.enrollment.activate` в фиксированном порядке ключей:

```php
public static function computeInputDigest(
    string $schoolId,
    string $studentId,
    string $educationForm,
    string $enrolledAt,
    string $actorId,
    ?string $classId,
    ?string $entryOrderId,
): string {
    $canonical = json_encode([
        'actor_id' => $actorId,
        'class_id' => $classId,
        'education_form' => $educationForm,
        'enrolled_at' => $enrolledAt,
        'entry_order_id' => $entryOrderId,
        'school_id' => $schoolId,
        'student_id' => $studentId,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return hash('sha256', $canonical);
}
```

> **Почему все 7 полей, включая `actor_id` и `school_id`:** `school.enrollment.activate` проверяет `input_hash` и authorization binding по `actor_id`, `school_id` и payload. Изменение любого из этих 7 полей при том же `activation_operation_id` гарантированно вызовет `409 idempotency_conflict` на стороне `school`; фиксация digest в `public_portal` отсекает несовместимый повтор **локально в TX1 до сетевого вызова**!

### 3.2. Пошаговое описание 3 фаз

```text
[Запрет внешней транзакции]
if (DB::transactionLevel() > 0) -> throw LogicException('Activation requires no enclosing transaction.')

=== ФАЗА 1 (TX1: Custody Allocation / Verification — короткая SQL TX) ===
DB::transaction():
  1. $request = EnrollmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
  2. Проверка статуса:
     - Если $request->status !== EnrollmentRequestStatus::Approved:
       throw new LogicException('Only approved enrollment requests can be activated.');
     (Сохраняет существующее поведение теста `EnrollmentActivationContourTest.php:144`!)
  3. Проверка school_id !== '' (и валидный UUID).
  4. Вычислить $digest = computeInputDigest($schoolId, $studentId, $educationForm, $enrolledAt, $actorId, $classId, $entryOrderId).
  5. Проверить custody:
     - ЕСЛИ $request->activation_operation_id === null:
         $operationId = (string) Str::uuid7();
         Записать в pub_enrollment_requests (через ShowcaseWriter — см. §3.3 о ShowcaseWriteGuard!):
           activation_operation_id = $operationId,
           activation_input_digest = $digest,
           activation_started_at   = now()
     - ИНАЧЕ (повтор после таймаута/сбоя):
         ЕСЛИ ! hash_equals((string) $request->activation_input_digest, $digest):
           throw new LogicException('Activation payload conflicts with retained activation custody.');
         $operationId = (string) $request->activation_operation_id;
  6. Вернуть ['school_id' => $schoolId, 'operation_id' => $operationId].
[TX1 COMMIT — row lock освобождён ДО сетевого IO!]

=== ФАЗА 2 (Network IO — СТРОГО ВНЕ SQL-транзакции!) ===
  1. Убедиться, что DB::transactionLevel() === 0.
  2. Вызвать $this->enrollments->activate(
       studentId: $studentId,
       schoolId: $schoolId,
       educationForm: $educationForm,
       enrolledAt: $enrolledAt,
       actorId: $actorId,
       classId: $classId,
       entryOrderId: $entryOrderId,
       operationId: $operationId,   // <-- СОХРАНЁННЫЙ UUIDv7 из TX1!
     );
  3. Обработка ошибок Фазы 2:
     - `wire:timeout:unknown` или любой `CapabilityUnavailable`:
       **НЕ ОЧИЩАТЬ** `activation_operation_id`, `activation_input_digest`, `activation_started_at`!
       Заявка остаётся в `status = 'approved'`, custody сохранена.
       Исключение пробрасывается вызывающему (`CapabilityUnavailable` с прежним reason).
       Следующий повтор `ActivateRequest::execute()` с теми же параметрами в TX1 возьмёт **ровно тот же** `activation_operation_id` и получит idempotent replay от `school`!
     - `wire:command_in_progress:unknown` (409 из S01):
       Аналогично — custody **НЕ очищается**, вызывающий может повторить позже с тем же `activation_operation_id`.

=== ФАЗА 3 (TX2: Compare-and-Finalize — короткая SQL TX) ===
  $this->writer->finalizeActivation(
      requestId: $requestId,
      enrollmentId: $enrollment->enrollmentId,
      actorId: $actorId,
      expectedSchoolId: $schoolId,
      expectedOperationId: $operationId,
  );
  Внутри finalizeActivation (в DB::transaction()):
    $updated = EnrollmentRequest::query()
        ->whereKey($requestId)
        ->where('school_id', $expectedSchoolId)
        ->where('status', EnrollmentRequestStatus::Approved->value)
        ->where('activation_operation_id', $expectedOperationId)
        ->update([
            'status' => EnrollmentRequestStatus::Enrolled->value,
            'enrollment_id' => $enrollmentId,
            'processed_by' => $actorId,
        ]);
    Если $updated === 0:
      Перечитать строку под lockForUpdate():
      - Если уже status === Enrolled && enrollment_id === $enrollmentId && activation_operation_id === $expectedOperationId:
        return (идемпотентный no-op при гонке финализации).
      - Иначе:
        throw new LogicException('Enrollment request custody changed before activation finalization.');
```

---

### 3.3. КРИТИЧЕСКАЯ ЛОВУШКА: `ShowcaseWriteGuard` и `StateMachineSqlGuard`

Внимательно изучите `modules/public/Showcase/src/Application/ShowcaseWriteGuard.php:26-51` и `ShowcaseServiceProvider.php:84-93`:

```php
// ShowcaseWriteGuard.php:31-35
if ($class === ShowcaseWriter::class && in_array($frame['function'], [
    'requestAction', 'registerAction', 'transitionAction', 'finalizeActivation',
], true)) {
    return;
}
```

1. Любой `UPDATE pub_enrollment_requests` (и Eloquent `save()`, и Query Builder `update()`) проверяется `ShowcaseWriteGuard` через `debug_backtrace()`!
2. Если `ActivateRequest` сам выполнит `EnrollmentRequest::query()->whereKey(...)->update(['activation_operation_id' => ...])`, сработает **`LogicException('showcase-enrollment-request-write-outside-service')`**!
3. При этом в `plan/core-ench/write-scopes.json` для `T12` файл `ShowcaseWriteGuard.php` **не входит** в `modify`, а `ShowcaseWriter.php` **входит**!
4. **Чистое решение без выхода за write-scope `T12`:**
   - В `ShowcaseWriter` добавить метод `beginActivationCustody(...)`, который внутри делегирует фактический `UPDATE pub_enrollment_requests` в `ShowcaseWriter::transitionAction(kind: 'begin_activation', ...)` (при этом `transitionAction` проверяет, что вызывается только для custody-полей и **не меняет** `status`!).
   - Проверим оба guard-а на этом пути:
     - `ShowcaseWriteGuard`: видит в стеке `ShowcaseWriter::transitionAction` → **РАЗРЕШЕНО**.
     - `StateMachineSqlGuard`: `UPDATE` НЕ содержит колонку `status` → **РАЗРЕШЕНО**.
   - В Фазе 3 (`TX2`): `ShowcaseWriter::finalizeActivation()` меняет `status = 'enrolled'`:
     - `ShowcaseWriteGuard`: видит `ShowcaseWriter::finalizeActivation` → **РАЗРЕШЕНО**.
     - `StateMachineSqlGuard`: в `ShowcaseServiceProvider.php:84-87` зарегистрирован `registerStatusWriteBypass(ShowcaseWriter::class, 'finalizeActivation')` → **РАЗРЕШЕНО**.

Эталонная реализация в `ShowcaseWriter.php`:

```php
/**
 * TX1 custody allocation/verification: идемпотентно фиксирует UUIDv7 и digest входа до сетевого вызова.
 *
 * @return array{school_id: string, operation_id: string}
 */
public function beginActivation(string $requestId, string $inputDigest): array
{
    return DB::transaction(function () use ($requestId, $inputDigest): array {
        $request = EnrollmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();

        if ($request->status !== EnrollmentRequestStatus::Approved) {
            throw new LogicException('Only approved enrollment requests can be activated.');
        }

        $schoolId = $request->school_id;
        if ($schoolId === '') {
            throw new LogicException('Enrollment request school identifier must be a UUID string.');
        }

        if ($request->activation_operation_id !== null) {
            if (! is_string($request->activation_input_digest) || ! hash_equals($request->activation_input_digest, $inputDigest)) {
                throw new LogicException('Activation payload conflicts with retained activation custody.');
            }

            return [
                'school_id' => $schoolId,
                'operation_id' => $request->activation_operation_id,
            ];
        }

        $operationId = (string) Str::uuid7();

        // Делегируем запись через transitionAction, чтобы соблюсти ShowcaseWriteGuard без обходов.
        $this->transitionAction(
            kind: 'begin_activation',
            subject: ['id' => $request->id, 'school_id' => $schoolId],
            payload: [
                'activation_operation_id' => $operationId,
                'activation_input_digest' => $inputDigest,
                'activation_started_at' => now(),
            ],
        );

        return [
            'school_id' => $schoolId,
            'operation_id' => $operationId,
        ];
    });
}
```

И ветка в `ShowcaseWriter::transitionAction()`:
```php
'begin_activation' => [
    'activation_operation_id' => $this->stringField(data: $payload, key: 'activation_operation_id'),
    'activation_input_digest' => $this->stringField(data: $payload, key: 'activation_input_digest'),
    'activation_started_at' => $payload['activation_started_at'] ?? now(),
],
```
(Без эмиссии события в `match ($kind)` — `default => null`.)

И обновлённая сигнатура `ShowcaseWriter::finalizeActivation()` (с обратной совместимостью по необязательным параметрам для существующих тестов):
```php
public function finalizeActivation(
    string $requestId,
    string $enrollmentId,
    string $actorId,
    ?string $expectedSchoolId = null,
    ?string $expectedOperationId = null,
): void {
    DB::transaction(function () use ($requestId, $enrollmentId, $actorId, $expectedSchoolId, $expectedOperationId): void {
        $query = EnrollmentRequest::query()
            ->whereKey($requestId)
            ->where('status', EnrollmentRequestStatus::Approved->value);

        if ($expectedSchoolId !== null) {
            $query->where('school_id', $expectedSchoolId);
        }
        if ($expectedOperationId !== null) {
            $query->where('activation_operation_id', $expectedOperationId);
        }

        $updated = $query->update([
            'status' => EnrollmentRequestStatus::Enrolled->value,
            'enrollment_id' => $enrollmentId,
            'processed_by' => $actorId,
        ]);

        if ($updated === 1) {
            return;
        }

        $current = EnrollmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail();
        if (
            $current->status === EnrollmentRequestStatus::Enrolled
            && $current->enrollment_id === $enrollmentId
            && ($expectedSchoolId === null || $current->school_id === $expectedSchoolId)
            && ($expectedOperationId === null || $current->activation_operation_id === $expectedOperationId)
        ) {
            return;
        }

        throw new LogicException('Enrollment request custody changed before activation finalization.');
    });
}
```

---

## 4. Обновление `EnrollmentService`, `HttpEnrollmentService` и `ShowcaseServiceProvider`

### 4.1. Порт `EnrollmentService` (`modules/public/Showcase/src/Application/Ports/School/EnrollmentService.php`)

```php
interface EnrollmentService
{
    public function activate(
        string $studentId,
        string $schoolId,
        string $educationForm,
        string $enrolledAt,
        string $actorId,
        ?string $classId = null,
        ?string $entryOrderId = null,
        ?string $operationId = null,
    ): EnrollmentData;
}
```

> **Обратная совместимость:** `?string $operationId = null` не ломает существующие unit/application тесты (`OwnerWireAdaptersTest.php`, `SchoolCoreAdaptersTest.php`), которые вызывают `activate()` с 5–7 аргументами.

### 4.2. `HttpEnrollmentService` (`modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php`)

- Обновить тип фабрики контекста: `private ?Closure $context = null` с поддержкой `(string $schoolId, ?string $operationId): CallContext` (и обратной совместимостью с `(string $schoolId): CallContext`, передавая оба аргумента в PHP — лишний аргумент closure безопасен!).
- Проверка `$operationId`: если `$operationId !== null && ! Str::isUuid($operationId)` → бросить `CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:invalid:not_applied')`.
- Построение `$context`:
  ```php
  $context = $this->context === null
      ? new CallContext($operationId ?? CallContext::uuid(), CallContext::uuid(), [
          'type' => 'school',
          'owner' => 'school',
          'id' => $schoolId,
          'purpose' => 'enrollment.activate',
      ])
      : ($this->context)($schoolId, $operationId);

  if ($operationId !== null && $context->operationId !== $operationId) {
      throw new CapabilityUnavailable(
          'public.school.enrollment_service.activate',
          'school',
          'wire:operation_mismatch:not_applied',
      );
  }
  ```
- Если `$this->context === null` и `$operationId !== null` — используется переданный `$operationId` напрямую. Если `$this->context !== null` — фабрика **обязана** встроить переданный `$operationId` в `CallContext::$operationId`.

### 4.3. `ShowcaseServiceProvider` (`modules/public/Showcase/src/ShowcaseServiceProvider.php:48-50`)

Заменить биндинг `EnrollmentService`:
```php
$this->app->bind(EnrollmentService::class, fn (): EnrollmentService => new HttpEnrollmentService(
    $this->schoolClient(),
    $this->app->make(TenantContext::class),
    static fn (string $schoolId, ?string $operationId = null): CallContext => new CallContext(
        operationId: $operationId ?? CallContext::uuid(),
        correlationId: CallContext::uuid(),
        scope: [
            'type' => 'school',
            'owner' => 'school',
            'id' => $schoolId,
            'purpose' => 'enrollment.activate',
        ],
    ),
));
```

---

## 5. Сценарии тестирования (`EnrollmentActivationContourTest.php` и Unit/Application)

Добавить/обновить следующие тесты:
1. **`wire:timeout:unknown` → повтор с теми же аргументами:**
   - Вызов 1: `DoubleServer` отдаёт `timeout` (`delay_ms = 1000`) → `CapabilityUnavailable(..., 'wire:timeout:unknown')`.
   - Проверяем БД: `status = Approved`, `enrollment_id = null`, `activation_operation_id` — валидный UUIDv7, `activation_input_digest` — 64-hex, `activation_started_at !== null`.
   - Вызов 2: `DoubleServer` переключается в `success`, повторяем `ActivateRequest::execute()` с теми же параметрами.
   - Проверяем HTTP history (`$this->history`): 2 запроса, у обоих **`$envelope1['operation_id'] === $envelope2['operation_id'] === $request->activation_operation_id`**!
   - Проверяем БД: `status = Enrolled`, `enrollment_id = $this->enrollmentId`, `activation_operation_id` сохранён.
2. **Конфликт изменённого входа при сохранённой custody:**
   - После вызова 1 (`timeout`, custody сохранена) повторяем `ActivateRequest::execute()` с другим `educationForm = 'part_time'` (или другим `studentId` / `classId`).
   - Ожидание: `LogicException('Activation payload conflicts with retained activation custody.')` **ДО сетевого вызова** (`history` по-прежнему имеет count = 1, второй HTTP-запрос НЕ ушёл в `school`!).
3. **`wire:unavailable:not_applied`:**
   - Custody остаётся на заявке (так как `activation_operation_id` уже выделен), повтор с тем же входом использует тот же `operation_id` и успешно завершается.
4. **Негативный тест TX2 compare-and-finalize:**
   - Если между TX1 и TX2 заявка была переведена в `cancelled` (или подменён `activation_operation_id`), `finalizeActivation()` бросает `LogicException` и не перезаписывает отменённую заявку.
5. **Запрет вызова внутри внешней SQL-транзакции:**
   - Вызов `ActivateRequest::execute()` при `DB::transactionLevel() > 0` немедленно бросает `LogicException` без сетевого вызова.

---

## 6. Чеклист ловушек ревьюера

- [ ] `ActivateRequest::execute()` проверяет `DB::transactionLevel() === 0` и выполняет сетевой вызов `EnrollmentService::activate()` **строго между TX1 и TX2**.
- [ ] `activation_operation_id` генерируется **один раз** (UUIDv7) под `lockForUpdate()` в TX1 и **никогда не очищается** при `wire:timeout:unknown` или `wire:unavailable:not_applied`.
- [ ] Повтор с изменённым входом (`studentId`, `educationForm`, `enrolledAt`, `actorId`, `classId`, `entryOrderId`) падает в TX1 по расхождению `activation_input_digest` **до** отправки HTTP-запроса.
- [ ] TX1 и TX2 проходят `ShowcaseWriteGuard` и `StateMachineSqlGuard` без обхода безопасности.
- [ ] TX2 проверяет одновременно `id`, `school_id`, `status = 'approved'` и `activation_operation_id = $expectedOperationId`.
- [ ] `ShowcaseServiceProvider` передаёт фабрику `CallContext`, сохраняющую переданный `$operationId` без генерации нового случайного UUID.
- [ ] Частичный уникальный индекс `WHERE activation_operation_id IS NOT NULL` и CHECK-ограничение пары колонок присутствуют в миграции.
