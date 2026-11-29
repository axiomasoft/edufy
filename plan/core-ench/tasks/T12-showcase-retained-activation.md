---
id: T12
slug: showcase-retained-activation
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S05]
audits: [TX]
evidence: plan/core-ench/evidence/T12.json
log_dir: storage/hybrid/modernization/T12
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T12: Стабильный `activation_operation_id` (UUIDv7) + digest в `pub_enrollment_requests` и передача `CallContext`

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` процесс активации одобренной заявки на зачисление из `public` (`Showcase`) в `school` (`Contingent`) не имеет удержанного custody-идентификатора операции:

1. **`modules/public/Showcase/src/Application/Enrollment/ActivateRequest.php:29-54`:** заявка читается без `lockForUpdate()`, без предварительной фиксации `activation_operation_id` и digest параметров активации. При `wire:timeout:unknown` или падении процесса между `activate()` (`L40-48`) и `finalizeActivation()` (`L50-54`) заявка остаётся в статусе `approved`.
2. **`modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php:38-41` и `modules/public/Showcase/src/ShowcaseServiceProvider.php:48-50`:** провайдер создаёт `HttpEnrollmentService` с `$context = null`, поэтому при каждом повторе `HttpEnrollmentService::activate()` генерирует **новый случайный** `CallContext::uuid()`. В результате `school.enrollment.activate` не распознаёт повторную попытку как idempotent replay, что ведёт к повторной попытке зачисления или ложному конфликту.
3. **Отсутствие контроля неизменности входа при повторе:** если на повторе после таймаута оператор передаёт изменённый `studentId`, `educationForm`, `classId`, `enrolledAt`, `entryOrderId` или `actorId`, расхождение не отсекается локально до сетевого вызова.
4. **Ограничение `ShowcaseWriteGuard` (`modules/public/Showcase/src/Application/ShowcaseWriteGuard.php:31-35`):** любые прямые `UPDATE pub_enrollment_requests` вне разрешённых методов `ShowcaseWriter` (`requestAction`, `registerAction`, `transitionAction`, `finalizeActivation`) блокируются `LogicException`.

**Цель задачи:** реализовать трёхфазный протокол активации (`TX1 custody allocation -> Network IO вне TX -> TX2 compare-and-finalize`) с колонками `activation_operation_id`, `activation_input_digest`, `activation_started_at` в `public_portal.pub_enrollment_requests`, фабрикой `CallContext` в `ShowcaseServiceProvider`, соблюдением `ShowcaseWriteGuard` и `StateMachineSqlGuard` без их ослабления, и полным покрытием в `EnrollmentActivationContourTest.php`, `OwnerWireAdaptersTest.php` и `SchoolCoreAdaptersTest.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`).

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D07` (стабильный `activation_operation_id` + immutable payload custody).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5.
- `plan/core-ench/specs/S05-showcase-activation.md`: §1–§6 (полный DDL миграции, формула `computeInputDigest`, трёхфазный протокол, решение для `ShowcaseWriteGuard` и `StateMachineSqlGuard`, обновления `EnrollmentService`/`HttpEnrollmentService`/`ShowcaseServiceProvider`, обязательные тесты и чеклист ревьюера).
- Из `read_scope` и `modify`:
  - `modules/public/Showcase/database/migrations/2026_09_18_100320_create_pub_enrollment_requests_table.php` (`L15-54`)
  - `modules/public/Showcase/src/Application/ShowcaseWriteGuard.php` (`L13-52`, только чтение)
  - `modules/public/Showcase/src/Application/Enrollment/ActivateRequest.php` (`L13-56`)
  - `modules/public/Showcase/src/Application/ShowcaseWriter.php` (`L161-179, 246-296`)
  - `modules/public/Showcase/src/Application/Ports/School/EnrollmentService.php` (`L8-19`)
  - `modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php` (`L18-66`)
  - `modules/public/Showcase/src/Domain/Models/EnrollmentRequest.php` (`L19-55`)
  - `modules/public/Showcase/src/ShowcaseServiceProvider.php` (`L45-94`)
  - `modules/public/Showcase/tests/Feature/Contours/EnrollmentActivationContourTest.php` (`L1-146`)

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T12`):

### Разрешено изменять (`modify`)
- `modules/public/Showcase/src/Application/Enrollment/ActivateRequest.php`
- `modules/public/Showcase/src/Application/ShowcaseWriter.php`
- `modules/public/Showcase/src/Application/Ports/School/EnrollmentService.php`
- `modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php`
- `modules/public/Showcase/src/Domain/Models/EnrollmentRequest.php`
- `modules/public/Showcase/src/ShowcaseServiceProvider.php`
- `modules/public/Showcase/tests/Unit/OwnerWireAdaptersTest.php`
- `modules/public/Showcase/tests/Application/SchoolCoreAdaptersTest.php`
- `modules/public/Showcase/tests/Feature/Contours/EnrollmentActivationContourTest.php`

### Разрешено создавать (`create`)
- `modules/public/Showcase/database/migrations/2026_11_30_000500_add_activation_custody.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T12.json`

### Область чтения (`read_scope`)
- `modules/public/Showcase/database/migrations/2026_09_18_100320_create_pub_enrollment_requests_table.php`

### Не трогать / Out-of-Scope
- `modules/public/Showcase/src/Application/ShowcaseWriteGuard.php` (не входит в `modify` — запись custody обязана проходить штатно через `ShowcaseWriter::transitionAction`).
- `modules/public/Showcase/database/migrations/2026_09_18_100320_create_pub_enrollment_requests_table.php` (историческая миграция, только чтение).
- Модули сервиса `school` (`Contingent`, `SchoolOrg`) и `packages/wire/`.
- Любые файлы из `plan/core-ench/inventory/generated-files.json` и `architecture/manifests/data-ownership.json` (регенерация выполняется в барьере `T17`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать миграцию `2026_11_30_000500_add_activation_custody.php`
Точно воспроизвести DDL из `S05` §2.1:
1. В `pub_enrollment_requests` добавить три nullable колонки:
   - `activation_operation_id` (`uuid`)
   - `activation_input_digest` (`char(64)`)
   - `activation_started_at` (`timestampTz`)
2. Создать частичный уникальный индекс:
   `CREATE UNIQUE INDEX pub_enrollment_requests_activation_op_uniq ON pub_enrollment_requests (activation_operation_id) WHERE activation_operation_id IS NOT NULL`
3. Добавить CHECK-ограничение пары колонок `pub_enrollment_requests_activation_custody_pair_chk`:
   либо все 3 поля `IS NULL`, либо все 3 `IS NOT NULL` и `activation_input_digest ~ '^[0-9a-f]{64}$'`.
4. Реализовать чистый `down()`, удаляющий ограничение, индекс и три колонки.

### Шаг 2. Обновить модель `EnrollmentRequest`
В `modules/public/Showcase/src/Domain/Models/EnrollmentRequest.php`:
- Добавить PHPDoc свойства `$activation_operation_id`, `$activation_input_digest`, `$activation_started_at` (`?CarbonImmutable`).
- В `casts()` добавить `'activation_started_at' => 'immutable_datetime'`.

### Шаг 3. Реализовать TX1 (`beginActivation`) и TX2 (`finalizeActivation`) в `ShowcaseWriter.php`
Точно по `S05` §3.3 (без нарушения `ShowcaseWriteGuard` и `StateMachineSqlGuard`):
1. Добавить `beginActivation(string $requestId, string $inputDigest): array` (возвращает `['school_id' => string, 'operation_id' => string]`):
   - Выполняется внутри короткой `DB::transaction()`.
   - Читает `EnrollmentRequest::query()->whereKey($requestId)->lockForUpdate()->firstOrFail()`.
   - Проверяет `$request->status === EnrollmentRequestStatus::Approved` (иначе `LogicException('Only approved enrollment requests can be activated.')`) и непустой `school_id`.
   - Если `$request->activation_operation_id !== null`: сверяет `hash_equals((string) $request->activation_input_digest, $inputDigest)` — при несовпадении бросает `LogicException('Activation payload conflicts with retained activation custody.')`; при совпадении возвращает сохранённый `operation_id`.
   - Если `activation_operation_id === null`: генерирует `$operationId = (string) Str::uuid7()` и делегирует запись в `$this->transitionAction(kind: 'begin_activation', subject: ['id' => $request->id, 'school_id' => $schoolId], payload: ['activation_operation_id' => $operationId, 'activation_input_digest' => $inputDigest, 'activation_started_at' => now()])`.
2. В `transitionAction()` добавить ветку `'begin_activation'`, обновляющую только `activation_operation_id`, `activation_input_digest`, `activation_started_at` (НЕ меняет колонку `status` и НЕ эмитит событие).
   - `ShowcaseWriteGuard` пропускает вызов через `ShowcaseWriter::transitionAction`.
   - `StateMachineSqlGuard` пропускает `UPDATE` без колонки `status`.
3. Обновить `finalizeActivation()` (с обратно-совместимыми опциональными параметрами `?string $expectedSchoolId = null, ?string $expectedOperationId = null`):
   - Выполняет compare-and-update по `id`, `status = 'approved'`, и (если переданы) `school_id = $expectedSchoolId` и `activation_operation_id = $expectedOperationId`.
   - Если `$updated === 0`: перечитывает строку под `lockForUpdate()` — если она уже `Enrolled` с тем же `enrollment_id`, `school_id` и `activation_operation_id`, возвращает без ошибки (идемпотентный no-op); иначе бросает `LogicException('Enrollment request custody changed before activation finalization.')`.

### Шаг 4. Реализовать 3 фазы в `ActivateRequest.php`
1. В начале `execute()` проверить:
   `if (DB::transactionLevel() > 0) { throw new LogicException('Activation requires no enclosing transaction.'); }`
2. Вычислить канонический `activation_input_digest` по всем 7 полям (`actor_id`, `class_id`, `education_form`, `enrolled_at`, `entry_order_id`, `school_id`, `student_id`) через `computeInputDigest(...)` (SHA-256 от `json_encode(..., JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)` с фиксированным алфавитным порядком ключей; убедиться, что `schoolId` берётся из заявки, если `execute()` не получает его аргументом, — тогда `beginActivation` принимает callback или вычисляет digest после чтения `$request->school_id` внутри TX1, чтобы `school_id` гарантированно участвовал в digest!).
3. **Фаза 1 (TX1):** вызвать `$custody = $this->writer->beginActivation(...)` — row-lock освобождается до сетевого вызова.
4. **Фаза 2 (Network IO строго вне TX):** проверить `DB::transactionLevel() === 0`, вызвать `$this->enrollments->activate(..., operationId: $custody['operation_id'])`. При любом `CapabilityUnavailable` (`wire:timeout:unknown`, `wire:command_in_progress:unknown`, `wire:unavailable:not_applied`) **НИКОГДА не очищать** `activation_operation_id` / `activation_input_digest` / `activation_started_at`, а пробросить исключение вызывающему.
5. **Фаза 3 (TX2):** вызвать `$this->writer->finalizeActivation(requestId: $requestId, enrollmentId: $enrollment->enrollmentId, actorId: $actorId, expectedSchoolId: $custody['school_id'], expectedOperationId: $custody['operation_id'])`.

### Шаг 5. Обновить `EnrollmentService`, `HttpEnrollmentService` и `ShowcaseServiceProvider`
1. В `modules/public/Showcase/src/Application/Ports/School/EnrollmentService.php`: добавить опциональный параметр `?string $operationId = null` в `activate(...)`.
2. В `modules/public/Showcase/src/Infrastructure/Clients/School/HttpEnrollmentService.php`:
   - Валидировать `$operationId !== null && ! Str::isUuid($operationId)` → бросать `CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:invalid:not_applied')`.
   - При `$this->context === null` создавать `new CallContext($operationId ?? CallContext::uuid(), CallContext::uuid(), [...])`.
   - При `$this->context !== null` вызывать `($this->context)($schoolId, $operationId)` и проверять: если `$operationId !== null && $context->operationId !== $operationId`, бросать `CapabilityUnavailable('public.school.enrollment_service.activate', 'school', 'wire:operation_mismatch:not_applied')`.
3. В `modules/public/Showcase/src/ShowcaseServiceProvider.php:48-50`: передать явную фабрику `static fn (string $schoolId, ?string $operationId = null): CallContext => new CallContext(operationId: $operationId ?? CallContext::uuid(), correlationId: CallContext::uuid(), scope: ['type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => 'enrollment.activate'])`.

### Шаг 6. Обновить тесты и зафиксировать `canonical_metadata_deltas`
1. В `OwnerWireAdaptersTest.php` и `SchoolCoreAdaptersTest.php`: добавить проверки передачи стабильного `$operationId` в `CallContext`, отклонения невалидного UUID и отклонения `operation_mismatch` от фабрики контекста.
2. В `EnrollmentActivationContourTest.php`: добавить все 5 сценариев из `S05` §5:
   - `wire:timeout:unknown` → повтор с теми же аргументами передаёт **идентичный** `operation_id` в HTTP envelope и финализирует заявку в `Enrolled`;
   - повтор с изменённым параметром (например `educationForm`) падает в TX1 до отправки второго HTTP-запроса (`count($this->history) === 1`);
   - `wire:unavailable:not_applied` сохраняет custody и успешно реплеится с тем же `operation_id`;
   - негативный тест TX2 compare-and-finalize при переходе заявки в `cancelled` между TX1 и TX2;
   - отказ при вызове `ActivateRequest::execute()` внутри открытой `DB::transaction()`.
3. В `plan/core-ench/evidence/T12.json` добавить `canonical_metadata_deltas` для барьера `T17`:
   - `target_barrier: "T17"`, `kind: "migration_added"`, `reason: "Added activation custody columns/index/check to public_portal.pub_enrollment_requests"`, `commands: ["php tools/bin/workspace manifest --write", "php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без регрессий:**
  - Поведение отказа для неодобренной заявки (`Only approved enrollment requests can be activated.`) в `EnrollmentActivationContourTest.php:144`.
  - Обратная совместимость вызовов `EnrollmentService::activate()` и `ShowcaseWriter::finalizeActivation()` с прежним числом аргументов.
- **Намеренно обновляется (расширяется новыми кейсами):**
  - `OwnerWireAdaptersTest.php`, `SchoolCoreAdaptersTest.php`, `EnrollmentActivationContourTest.php` — дополняются проверками стабильного `operation_id`, `activation_input_digest`, конфликта входа и compare-and-finalize.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T12

tools/bin/suite public Showcase unit \
  2>&1 | tee storage/hybrid/modernization/T12/showcase-unit.log

tools/bin/suite public Showcase application \
  2>&1 | tee storage/hybrid/modernization/T12/showcase-application.log

tools/bin/suite public Showcase integration --filter=EnrollmentActivationContourTest \
  2>&1 | tee storage/hybrid/modernization/T12/showcase-integration.log

php tools/bin/plan-check --verify-diff T12 \
  2>&1 | tee storage/hybrid/modernization/T12/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T12 \
  2>&1 | tee storage/hybrid/modernization/T12/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все 3 прогона `Showcase` (`unit`, `application`, `integration`) завершаются с `exit 0`, 0 skipped.
- В `EnrollmentActivationContourTest` подтверждено совпадение `$envelope1['operation_id'] === $envelope2['operation_id'] === $request->activation_operation_id` и блокировка конфликтующего повтора без отправки 2-го HTTP-запроса.
- `plan-check --verify-diff T12` и `--verify-evidence T12`: `exit 0`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Новые колонки в `pub_enrollment_requests` имеют `NULL` по умолчанию для всех исторических заявок; частичный индекс и CHECK-ограничение пары допускают `(NULL, NULL, NULL)`.
  - Опциональные параметры `$operationId = null` и `$expectedSchoolId = null, $expectedOperationId = null` не ломают существующие вызовы.
- **Безопасный откат:**
  - Миграция имеет обратимый `down()`; перед откатом в продакшне нужно убедиться, что нет активных незавершённых активаций (`status = 'approved' AND activation_operation_id IS NOT NULL`).

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T12.json`:

- [ ] `ActivateRequest::execute()` отказывается запускаться внутри внешней транзакции (`DB::transactionLevel() > 0`) и вызывает `EnrollmentService::activate()` строго между TX1 и TX2.
- [ ] `activation_operation_id` генерируется ровно один раз (UUIDv7) под `lockForUpdate()` в TX1 и **никогда не очищается** при `wire:timeout:unknown` или `wire:unavailable:not_applied`.
- [ ] Digest `activation_input_digest` покрывает все 7 полей входа (`school_id`, `student_id`, `education_form`, `enrolled_at`, `actor_id`, `class_id`, `entry_order_id`); повтор с изменённым полем падает в TX1 до отправки HTTP-запроса.
- [ ] TX1 (`beginActivation` через `ShowcaseWriter::transitionAction`) и TX2 (`finalizeActivation`) проходят `ShowcaseWriteGuard` и `StateMachineSqlGuard` без модификации guard-классов.
- [ ] TX2 выполняет compare-and-finalize по `id`, `school_id`, `status = 'approved'` и `activation_operation_id`, не перезаписывая отменённую заявку.
- [ ] `ShowcaseServiceProvider` передаёт фабрику `CallContext`, сохраняющую переданный `$operationId`, а `HttpEnrollmentService` проверяет соответствие `$context->operationId === $operationId`.
- [ ] Миграция содержит частичный уникальный индекс `WHERE activation_operation_id IS NOT NULL` и CHECK-ограничение пары всех 3 колонок.
- [ ] `plan-check --verify-diff T12` возвращает `exit 0`.
