---
id: T05
slug: student-authority-and-payload-boundaries
wave: 1
kind: source
depends_on: [T01]
specs: [S00, S11]
audits: [OPS, NEW]
evidence: plan/core-ench/evidence/T05.json
log_dir: storage/hybrid/modernization/T05
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T05: Обязательная Identity-валидация и рекурсивный allowlist в Student `AssistedProcessController`

## 1. Цель и наблюдаемый дефект

В базовом снимке `6503d7ba675645364dd5475f927e4c42a0a94125` в Student BFF выявлены три критических дефекта безопасности на границе авторизации и полезной нагрузки (`S11` Части I–II):

1. **Онлайн-валидация proof в Identity отключена по умолчанию (`apps/student/config/student.php:11`, `apps/student/app/Workspace/AssistedProcessController.php:243`):**
   - `'workspace_validate_identity' => env('STUDENT_WORKSPACE_VALIDATE_IDENTITY', false)` и `if (config('student.workspace_validate_identity', false))`.
   - В продакшне отозванная или заблокированная в Identity сессия продолжает приниматься до истечения локального `expires_at` в сессии/cookie; кроме того, отсутствует проверка, что `account_id`, возвращённый Identity, совпадает с уже записанным в `identity_proof['account_id']`.
2. **Поверхностный 1-уровневый denylist на входе `action_payload` (`apps/student/app/Workspace/AssistedProcessController.php:142-146`):**
   - Проверяется только `array_keys($actionPayload)` на глубине 1 против `self::FORBIDDEN_AUTHORITY_KEYS`.
   - Вложенные объекты вроде `{"nested": {"infer_official_grade": true}}`, произвольные посторонние ключи `{"extra_field": 1}` и глубоко вложенные DoS-деревья проходят напрямую в `$digest` и в `$this->relay->confirmAssistedProcessAction(...)`.
3. **Поверхностный 4-ключевой `unset(...)` на выходе (`apps/student/app/Workspace/AssistedProcessController.php:286`):**
   - `unset($body['actor_credential'], $body['service_credential'], $body['private_text'], $body['internal_teacher_note']);` очищает только 4 ключа верхнего уровня.
   - Любые вложенные чувствительные поля в `proposal.facts.*` (`internal_teacher_note`, `peer_comparison_ranking`, `other_students_grades`) или неожиданные поля от upstream relay утекают в браузер, если сам relay не отфильтровал их.

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T01]` (`plan/core-ench/evidence/T01.json` имеет `status: "done"`).

Обязательно прочитать перед началом правок:
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–3, §5.
2. `plan/core-ench/specs/S11-student-and-session-security.md`:
   - `Часть I` (`L16-94`) — fail-closed `workspace_validate_identity`, критическая ловушка autoload (`App\Workspace\` НЕ в PSR-4 `apps/student/composer.json`!), связка `account_id` и правило `unavailable != authenticated`;
   - `Часть II` (`L97-285`) — полная спецификация `AssistedProcessPayloadPolicy` (входной рекурсивный allowlist с `MAX_DEPTH=4`, `MAX_NODES=64`, `MAX_STRING_BYTES=1000`, схема `(process_kind, audience)` и выходная рекурсивная проекция `projectResponseBody()`);
   - `Чеклист ловушек ревьюера` (`L426-434`, пункты `T05`).
3. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `apps/student/src/Auth/IdentityRelay.php`
   - `apps/student/app/Workspace/WorkspaceController.php`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: false`):

- **`modify`:**
  - `apps/student/config/student.php`
  - `apps/student/app/Workspace/AssistedProcessController.php`
  - `apps/student/tests/Component/SchoolProcessAssistedJourneyTest.php`
  - `apps/student/tests/Component/ParentAssistedJourneyTest.php`
  - `apps/student/tests/Fixtures/SyntheticStudentAssistedProcessRelay.php`
- **`create`:**
  - `apps/student/app/Workspace/AssistedProcessPayloadPolicy.php`
- **`evidence`:**
  - `plan/core-ench/evidence/T05.json`
- **`read_scope`:**
  - `apps/student/src/Auth/IdentityRelay.php`
  - `apps/student/app/Workspace/WorkspaceController.php`

### Не трогать / Out-of-Scope
- `apps/student/src/StudentServiceProvider.php` (удаление хардкода `session.driver => 'file'` и выравнивание `SESSION_SECURE_COOKIE`) — это задача `T21` (Wave 5).
- `apps/student/app/Workspace/bootstrap.php`, `apps/student/app/Workspace/WorkspaceController.php`, `apps/student/src/Auth/IdentityRelay.php`, `apps/student/composer.json` — вне `write_scope` `T05`.
- `tools/bin/compose-prod`, `compose.prod.yaml`, `compose.prod.files.yaml` — вне `write_scope` `T05`.
- Любые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Подключить `AssistedProcessPayloadPolicy.php` и переключить безопасный дефолт в `apps/student/config/student.php`
> **Критическая ловушка autoload:** в `apps/student/composer.json:62-64` PSR-4 мапит `"App\\"` на `src/`, а классы из `apps/student/app/Workspace/` подключаются через `require_once` (см. `apps/student/config/student.php:5`). Поскольку `bootstrap.php` не входит в `write_scope` `T05`, **обязательно** подключить `AssistedProcessPayloadPolicy.php` через `require_once` и в `apps/student/config/student.php`, и в `apps/student/app/Workspace/AssistedProcessController.php`.

В `apps/student/config/student.php`:
1. Добавить сразу после `require_once dirname(__DIR__).'/app/Workspace/bootstrap.php';`:
   ```php
   require_once dirname(__DIR__).'/app/Workspace/AssistedProcessPayloadPolicy.php';
   ```
2. Изменить дефолт `workspace_validate_identity` (`L11`):
   ```php
   'workspace_validate_identity' => env('STUDENT_WORKSPACE_VALIDATE_IDENTITY', true),
   ```

### Шаг 2. Создать `apps/student/app/Workspace/AssistedProcessPayloadPolicy.php`
Реализовать `final readonly class AssistedProcessPayloadPolicy` в namespace `App\Workspace` строго по `S11` §2.2 (`L114-277`):

1. **Константы ограничений и запрещённых ключей:**
   - `public const int MAX_DEPTH = 4;`
   - `public const int MAX_NODES = 64;`
   - `public const int MAX_STRING_BYTES = 1000;`
   - `public const array FORBIDDEN_KEYS`: `actor_id`, `parent_id`, `teacher_id`, `role`, `roles`, `permissions`, `grants`, `acting_as`, `actor_credential`, `service_credential`, `policy_approved`, `official_mark_id`, `official_mark_value`, `infer_official_grade`, `internal_teacher_note`, `peer_comparison_ranking`, `other_students_grades`, `private_text`, `sql`, `debug`, `trace`.

2. **Входной метод `validateActionPayload(string $processKind, string $audience, array $actionPayload): array`:**
   Возвращает структурированный результат:
   - при успехе: `['ok' => true, 'payload' => $sanitizedPayload]` (только разрешённые канонизированные ключи);
   - при ошибке: `['ok' => false, 'state' => 'denied'|'invalid_input', 'status' => 422, 'reason' => string]`.

   Строгий порядок проверок:
   1. **Рекурсивный обход всего дерева `$actionPayload`** (с подсчётом `$depth` и `$nodes`, с остановкой при превышении `MAX_DEPTH` или `MAX_NODES`):
      - Если на **любой** глубине встречен строковый ключ из `FORBIDDEN_KEYS` (проверять и вложенные массивы!) → немедленно вернуть `['ok' => false, 'state' => 'denied', 'status' => 422, 'reason' => 'forged_authority_or_grade_inference_rejected']`.
      - Если превышена глубина `> MAX_DEPTH` или число узлов `> MAX_NODES` → вернуть `['ok' => false, 'state' => 'invalid_input', 'status' => 422, 'reason' => 'action_payload_complexity_exceeded']`.
      - Если встречена строка с `\0`, невалидным UTF-8 (`! mb_check_encoding($v, 'UTF-8')`) или `strlen($v) > MAX_STRING_BYTES` → вернуть `['ok' => false, 'state' => 'invalid_input', 'status' => 422, 'reason' => 'invalid_action_payload_string']`.
   2. **Проверка поддерживаемого `(process_kind, audience)`:**
      - `parent_meeting_agenda`: допустимые `audience = ['school_staff']`; допустимые ключи:
        - `publish_agenda`: `bool`
        - `note`: `?string` (`strlen <= 500`)
        - `agenda_items`: `list<string>` (≤ 20 элементов, каждый `is_string`, `strlen <= 200`)
      - `parent_progress_explanation`: допустимые `audience = ['parent']`; допустимые ключи:
        - `acknowledged`: `bool`
        - `follow_up_question`: `?string` (`strlen <= 500`)
      - `student_study_plan_review`: допустимые `audience = ['student', 'parent', 'school_staff']`; допустимые ключи:
        - `acknowledged`: `bool`
        - `confirmed_steps`: `list<string>` (≤ 20 элементов, каждый `is_string`, `strlen <= 200`)
      - Неизвестный `process_kind` или несоответствие `audience` → `['ok' => false, 'state' => 'invalid_input', 'status' => 422, 'reason' => 'unsupported_process_kind']`.
   3. **Строгий allowlist ключей и типов:**
      - Любой ключ, отсутствующий в схеме для `$processKind`, или неверный тип значения (например, массив там, где ожидается `bool`/`?string`, или ассоциативный массив там, где ожидается `list<string>`) → `['ok' => false, 'state' => 'invalid_input', 'status' => 422, 'reason' => 'disallowed_action_payload_field']`.
      - Собрать и вернуть только разрешённые ключи в `$sanitizedPayload` (отсортированные детерминированно или в порядке схемы).

3. **Выходной метод `projectResponseBody(array $body, ?string $processKind = null): array`:**
   Реализовать строго по `S11` §2.2.2 (`L172-276`):
   - `OUTPUT_TOP_LEVEL_ALLOWLIST` для 11 допустимых состояний (`ready`, `action_confirmed`, `nonconfirmable_preview`, `stale_fact_revision`, `conflict`, `denied`, `consent_revoked`, `expired`, `not_found`, `invalid_input`, `unavailable`).
   - Неизвестный `state` сводится к fail-closed `['state' => 'unavailable']`.
   - Поле `witness` включается **только** при `app()->environment('testing')`.
   - Внутри `proposal` допускаются только `suggested_action` (`string`) и `facts` (`array`), причём внутри `proposal.facts` допускаются **только** скалярные/`null` значения из `PROPOSAL_FACTS_ALLOWLIST[$effectiveKind]` (`parent_meeting_agenda` → `class_label`, `agenda_draft`, `meeting_date`; `parent_progress_explanation` → `attendance_summary`, `progress_summary`, `subject_label`; `student_study_plan_review` → `topic_label`, `plan_summary`) и никогда не допускается ни один ключ из `FORBIDDEN_KEYS`.
   - Любые посторонние ключи на верхнем или вложенном уровне (например `proposal.secret_leak`, `proposal.facts.internal_teacher_note`, `proposal.facts.peer_comparison_ranking`, `nested.actor_credential`) полностью отбрасываются.

### Шаг 3. Обновить `apps/student/app/Workspace/AssistedProcessController.php`
1. В начале файла добавить `require_once __DIR__.'/AssistedProcessPayloadPolicy.php';`.
2. Создать/использовать `AssistedProcessPayloadPolicy` (например, опциональный параметр конструктора `private AssistedProcessPayloadPolicy $payloadPolicy = new AssistedProcessPayloadPolicy` или ленивое/прямое поле, чтобы не ломать существующее DI-разрешение контроллера без правки `bootstrap.php`).
3. **В `confirmAction()` (`L142-171`):**
   - Заменить 1-уровневый цикл `foreach (array_keys($actionPayload) ...)` (`L142-146`) на вызов `$validation = $this->payloadPolicy->validateActionPayload($processKind, $audience, $actionPayload)`.
   - Если `! $validation['ok']`, немедленно вернуть `$this->reply($validation['state'], $validation['status'], ['reason' => $validation['reason']])` — **до** расчёта `$digest` и **до** вызова `$this->relay->confirmAssistedProcessAction(...)`.
   - В расчёт `$digest` (`L148-158`) и в вызов `$this->relay->confirmAssistedProcessAction(...)` (`L160-169`) передавать строго канонизированный `$sanitizedPayload = $validation['payload']`!
   - Передать `$processKind` в `finalizeRelayResult($request, $result, $processKind)`.
4. **В `show()` (`view`) и `reconcileAction()`:**
   - В `show()` передавать `$processKind` в `finalizeRelayResult($request, $result, $processKind)` (и при необходимости проверять рекурсивно запрещённые ключи в `precheck()`, если в query/body переданы вложенные массивы!).
   - В `reconcileAction()` передавать `$processKind = null` (`projectResponseBody()` возьмёт `$body['process_kind']` из ответа relay).
5. **В `authenticateAiProof()` (`L243-262`):**
   - Реализовать fail-closed логику строго по `S11` §1.2 (`L56-93`):
     - `$validateIdentity = (bool) config('student.workspace_validate_identity', true);`
     - Если `! $validateIdentity`:
       - если `! app()->environment('testing')`: очистить `['identity_proof', 'workspace_custody']` и вернуть `$this->reply('unavailable', 503, ['reason' => 'identity_validation_required'])`!
       - если `testing`: разрешить opt-out для изолированных component-фикстур.
     - Иначе (валидация включена):
       - вызвать `$reply = $this->identity->validate('ai', $proof['credential'])`;
       - проверить `$reply !== null`, `status() === 200`, `status === 'done'`, `outcome === null`, `error === null`, валидные `account_id` (UUID), `session_revision >= 1`, `principal_revision >= 1`, `$this->future($facts['expires_at'])`, совпадение `expires_at === $proof['expires_at']`, и **совпадение `account_id`**: `($accountId !== null && ! hash_equals($accountId, $facts['account_id']))` → отказ + очистка `['identity_proof', 'workspace_custody']`;
       - при статусах `[401, 403, 419, 422]` → вернуть `$this->reply('denied', $status)`;
       - при любых иных ответах / `null` / `500` / `502` / `503` / таймауте → вернуть `$this->reply('unavailable', 503)`.
6. **В `finalizeRelayResult(Request $request, array $result, ?string $processKind = null)` (`L273-289`):**
   - Удалить поверхностный 4-ключевой `unset(...)` (`L286`).
   - Заменить его на `$projected = $this->payloadPolicy->projectResponseBody($body, $processKind);`.
   - Если `$body` имел неизвестный `state` (и свернулся в `unavailable`), статус также привести к `503` (если был `2xx`).
   - Вернуть `new JsonResponse($projected, $status)`.

### Шаг 4. Расширить фикстуру и компонентные тесты (`T05`)
1. **`apps/student/tests/Fixtures/SyntheticStudentAssistedProcessRelay.php`:**
   - Добавить опциональный переключатель/метод (например `public bool $injectLeakedFields = false;`), позволяющий в тесте намеренно вернуть в ответе relay неочищенные вложенные поля (`proposal.facts.internal_teacher_note`, `proposal.facts.peer_comparison_ranking`, `proposal.secret_leak`, `nested_debug.actor_credential`) и подсчитывать число вызовов `confirmCalls` / `readCalls` — чтобы доказать, что фильтрацию гарантирует сам `AssistedProcessController` + `AssistedProcessPayloadPolicy`, а не добрая воля relay!
2. **`apps/student/tests/Component/SchoolProcessAssistedJourneyTest.php`:**
   - Сохранить все существующие тесты зелёными (в `setUp()` явно указано `'student.workspace_validate_identity' => false` в `APP_ENV=testing`).
   - Добавить тесты:
     - Вложенный forbidden-ключ `action_payload: ['nested' => ['infer_official_grade' => true]]` и `['deep' => ['a' => ['role' => 'admin']]]` → `422`, `state = 'denied'`, `reason = 'forged_authority_or_grade_inference_rejected'`, `relay` НЕ вызывается (`confirmCalls === 0`).
     - Неизвестный ключ `action_payload: ['extra_field' => 1]`, неверный тип `['publish_agenda' => 'yes']`, неизвестный `process_kind` и превышение глубины (`> 4` уровней) → `422`, `state = 'invalid_input'`, `relay` НЕ вызывается.
     - Проверка fail-closed в `production`: установить `app()['env'] = 'production'` (с восстановлением `'testing'` в `finally`) и `config(['student.workspace_validate_identity' => false])` → `503`, `state = 'unavailable'`, `reason = 'identity_validation_required'`, сессия очищена, `relay` НЕ вызывается.
3. **`apps/student/tests/Component/ParentAssistedJourneyTest.php`:**
   - Добавить тест на утечку во вложенном ответе relay (`$this->witness->injectLeakedFields = true`): ответ `200 ready` содержит `proposal.facts.attendance_summary`, но НЕ содержит `internal_teacher_note`, `peer_comparison_ranking`, `secret_leak`, `nested_debug`, `actor_credential`.
   - Добавить тесты с `config(['student.workspace_validate_identity' => true])` и моком/Http::fake для `IdentityRelay::validate()`:
     - при `503`/timeout/`null` → `503`, `state = 'unavailable'`, сессия очищена (`identity_proof` удалён), `relay` НЕ вызывается;
     - при `401`/`403` от Identity → `401`/`403`, `state = 'denied'`, сессия очищена, `relay` НЕ вызывается;
     - при расхождении `account_id` между `identity_proof` и ответом Identity → `503`/`denied`, сессия очищена, `relay` НЕ вызывается;
     - при валидном `200 done` от Identity → запрос проходит к `relay` и возвращает `200 ready`.
   - Проверить дефолт из `apps/student/config/student.php`: при отсутствии env `STUDENT_WORKSPACE_VALIDATE_IDENTITY` значение равно `true`.

### Шаг 5. Сформировать `plan/core-ench/evidence/T05.json`
`canonical_metadata_deltas`: `[]` (миграции, `composer.json`, контракты и манифесты в `T05` не изменялись).

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:** все существующие сценарии в `apps/student/tests/Component/` (включая `StudentSessionContinuationTest`, `WorkspaceController`-тесты, существующие happy-path и hold/consent сценарии в `SchoolProcessAssistedJourneyTest` и `ParentAssistedJourneyTest`).
- **Намеренно расширяются:** `SchoolProcessAssistedJourneyTest.php`, `ParentAssistedJourneyTest.php`, `SyntheticStudentAssistedProcessRelay.php` — добавляются негативные тесты на рекурсивный allowlist, утечку вложенных полей relay и fail-closed Identity-валидацию.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T05

php tools/bin/test service student --suite component \
  2>&1 | tee storage/hybrid/modernization/T05/student-component.log

php tools/bin/plan-check --verify-evidence T05 \
  2>&1 | tee storage/hybrid/modernization/T05/verify-evidence.log

php tools/bin/plan-check --verify-diff T05 \
  2>&1 | tee storage/hybrid/modernization/T05/verify-diff.log
```

Ожидаемые результаты:
- `php tools/bin/test service student --suite component` проходит полностью с `exit 0` (`0` skipped, `0` failed).
- `plan-check --verify-evidence T05` и `--verify-diff T05` завершаются с `exit 0`.

## 7. Совместимость и безопасный откат

- Валидные клиенты, передающие документированные ключи `action_payload` (`publish_agenda`, `acknowledged`, `note`, `agenda_items`, `follow_up_question`, `confirmed_steps`) и проходящие стандартную Identity-валидацию, работают без изменений.
- Изолированные `testing`-тесты с явным `config(['student.workspace_validate_identity' => false])` сохраняют работоспособность; в любом не-`testing` окружении отключение валидации заблокировано fail-closed.
- Откат: `git checkout -- apps/student/config/student.php apps/student/app/Workspace/AssistedProcessController.php apps/student/tests/` и удаление `apps/student/app/Workspace/AssistedProcessPayloadPolicy.php`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T05.json` (`reviewer_traps_verified`):

- [ ] В `apps/student/config/student.php` значение `workspace_validate_identity` по умолчанию `true`, а `AssistedProcessPayloadPolicy.php` подключён через `require_once` (т.к. `App\Workspace\` не входит в PSR-4 `src/`).
- [ ] При `APP_ENV=production` и `workspace_validate_identity=false` `AssistedProcessController` отказывает fail-closed (`503 identity_validation_required`), очищает сессию и не обращается к relay.
- [ ] При `IdentityRelay::validate()` → `null` / `503` / таймаут / несовпадении `account_id` сессия очищается и возвращается отказ (`unavailable` никогда не трактуется как authenticated).
- [ ] `action_payload` валидируется рекурсивным allowlist с лимитами `MAX_DEPTH=4`, `MAX_NODES=64`, `MAX_STRING_BYTES=1000`; вложенный `{"nested": {"infer_official_grade": true}}` отклоняется с `422 denied`, а неизвестный ключ — с `422 invalid_input` до вызова relay.
- [ ] В `finalizeRelayResult()` удалён 4-ключевой `unset(...)` и заменён на рекурсивную проекцию `AssistedProcessPayloadPolicy::projectResponseBody()`; доказано тестом с инъекцией утечки из relay, что вложенные `internal_teacher_note`, `peer_comparison_ranking`, `actor_credential` вырезаются самим контроллером.
- [ ] `StudentServiceProvider.php`, `WorkspaceController.php` и все `GEN`-файлы не тронуты; `plan-check --verify-diff T05` прошёл с `exit 0`.
