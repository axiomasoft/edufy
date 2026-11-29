---
id: T19
slug: versioned-jcs-and-legacy-replay
wave: 5
kind: source
depends_on: [T17]
specs: [S00, S02]
audits: [WIRE]
evidence: plan/core-ench/evidence/T19.json
log_dir: storage/hybrid/modernization/T19
executor: gpt-6.2-astra
reviewer: [gemini-4-neon]
---

# T19: RFC 8785 `JsonCanonicalizer` (`jcs-sha256-v1:`) с dual-read совместимостью legacy 64-hex и `Government` `actorHash`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` расчёт отпечатка команды `WireKernel::inputHash()` (`packages/wire/src/Server/WireKernel.php:55-67,154-173`) и проверки отпечатка у 4 владельцев имеют четыре дефекта:

1. **Нестандартная канонизация с потерей типов JSON:**
   - `WireKernel.php:56` декодирует тело как ассоциативный массив `json_decode($body, true)` и передаёт его в `inputHash()` (`L155-173`).
   - В PHP пустой JSON-объект `{}` и пустой JSON-массив `[]` оба превращаются в `[]` (`array_is_list([]) === true`), поэтому `{"payload":{}}` и `{"payload":[]}` дают одинаковый хеш.
   - Сортировка `ksort($v)` (`L160`) выполняется по байтам UTF-8, а не по UTF-16 code units, как требует RFC 8785 §3.2.3 (символы вне BMP вроде `U+1F600` попадают после `U+FB33`, что противоречит JCS).
   - Сериализация чисел с плавающей точкой через PHP `json_encode()` не гарантирует точного соответствия ES2015 `Number.prototype.toString()` (RFC 8785 §3.2.2.3).
   - Дублирующиеся ключи в сыром JSON (`{"a":1,"a":2}`) молча перезаписываются `json_decode()` вместо отклонения запроса.
2. **Неверсионный формат отпечатка:**
   - Текущий хеш — неразмеченный 64-hex SHA-256 без префикса схемы, что мешает безопасной эволюции алгоритма канонизации без ложных `409 idempotency_conflict` на существующих записях.
3. **Прямое сравнение `hash_equals($stored, $hash)` без dual-read в владельцах:**
   - `WireKernel.php:117` сравнивает `$stored->inputHash` напрямую с одним `$hash`.
   - `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php:97,113,167-174` (`assertBinding`) сравнивает `input_hash` в `ai_wire_commands` и `ai_run_request_admissions` напрямую.
   - `modules/moderation/Moderation/src/Application/Boundary/CommandAdmission.php:29` сравнивает `$existing->input_hash` напрямую.
   - `modules/platform/Platform/src/Presentation/Internal/PolicyIntentHandlers.php:44` сравнивает `$stored->inputHash` напрямую.
   - `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php:57,77,308-311` вычисляет производный `actorHash($initial, $hash)` = `hash('sha256', $accountId . "\0" . $wireHash)` и сравнивает его напрямую с `$existing->input_hash` (`L57`), что сломает replay существующих `vetting_approval_intents` при переходе `$wireHash` на `jcs-sha256-v1:...`.

**Цель задачи:** после Expand-миграций `T10` (расширивших все `input_hash` до `varchar(96)` с CHECK на `64-hex | jcs-sha256-v1:64-hex`) реализовать полноценный RFC 8785 `JsonCanonicalizer` и dual-read `InputFingerprint`, переключить запись новых команд на `jcs-sha256-v1:<sha256>` при 100% сохранении бессрочной проверки legacy 64-hex записей на replay во всех точках (`WireKernel`, `AiCore`, `Moderation`, `Government`, `Platform`).

## 2. Предусловия и обязательное чтение

### Предусловия
- Задача `T03` (Wave 1) и барьер `T08` завершены: `WireKernel` уже использует фазы `observeReplay` / `prepareCommand` / `try_lock`.
- Задача `T10` (Wave 3) и барьер `T17` завершены со статусом `"done"`: все целевые колонки `input_hash` (включая `Government`) уже расширены до `varchar(96)` с CHECK `^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$`.

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §5.
2. `plan/core-ench/specs/S02-versioned-jcs.md` — полностью (§1–§5: формат `InputFingerprint`, требования RFC 8785, UTF-16BE сортировка, ES2015 числа, строгий парсинг дубликатов ключей, golden-векторы Appendix B, чеклист ловушек).
3. `plan/core-ench/decisions.md` — решение `D04` (Expand → Dual-Read → Write, запрет 30-дневного автоудаления legacy-верификатора).
4. Обязательный файл `read_scope`:
   - `plan/core-ench/inventory/hash-stores.json`

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `packages/wire/src/Server/WireKernel.php`
- `packages/wire/src/Server/OperationRequest.php`
- `packages/wire/src/Server/StoredOutcome.php`
- `packages/wire/tests/KernelTest.php`
- `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`
- `modules/moderation/Moderation/src/Application/Boundary/CommandAdmission.php`
- `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php`
- `modules/platform/Platform/src/Presentation/Internal/PolicyIntentHandlers.php`

### Разрешено создавать (`create`)
- `packages/wire/src/Server/InputFingerprint.php`
- `packages/wire/src/Server/JsonCanonicalizer.php`
- `packages/wire/tests/CanonicalFingerprintTest.php`
- `packages/wire/tests/Fixtures/jcs-vectors.json`
- `tools/tests/wire-fingerprint-compatibility.php`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T19.json`

### Только для чтения (`read_scope`)
- `plan/core-ench/inventory/hash-stores.json`

### Не трогать / Out-of-Scope
- **НЕ изменять** DDL-миграции (`T10` уже выполнил Expand; Contract-удаление legacy 64-hex запрещено по `D04`).
- **НЕ изменять** независимые не-wire хеши: `commerce.bil_reservations.request_hash`, `ai.ai_tasks.request_hash`, `files.att_prepared_attachments.prepare_input_hash`, `moderation.mod_held_review_decisions.content_hash`, `Government` `PreparedAttachmentInput::hash`.
- **НЕ изменять** `packages/wire/src/Server/HandlerRegistry.php` и `packages/wire/src/Server/PostgresIdempotencyRegistry.php` (не входят в `write_scope` `T19`; все существующие сигнатуры `prepareCommand(OperationRequest $request, string $hash, string $binding)` сохраняются совместимыми за счёт передачи `$fingerprint` через свойство `OperationRequest::$fingerprint`).
- **НЕ изменять** ни один файл из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `packages/wire/src/Server/JsonCanonicalizer.php` (полный RFC 8785)
Реализовать `final class JsonCanonicalizer` с публичными методами:
- `public static function parseStrict(string $rawJson): mixed`
  1. Выполнить собственный строгий лексический/рекурсивный проход по `$rawJson` (проверка валидного UTF-8, отсутствие дублирующихся ключей на **любом** уровне вложенности JSON-объектов после декодирования JSON escape-последовательностей `\uXXXX`, включая суррогатные пары).
  2. При обнаружении дублирующегося ключа (например `{"a":1,"a":2}` или `{"a":1,"\u0061":2}`) бросать `InvalidArgumentException('Duplicate JSON object key.')` (или специализированный флаг/код, который `WireKernel` транслирует в `ErrorCode::Invalid` с деталью `['pointer' => ..., 'reason' => 'json.duplicate_key']`).
  3. Декодировать JSON с сохранением различия объект/массив: `json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR)` (объект → `stdClass`, массив → `list<mixed>`).
- `public static function canonicalize(mixed $value): string`
  1. **`null`** → `'null'`, **`bool`** → `'true'` / `'false'`.
  2. **`int`** → `(string) $value`.
  3. **`float`** → строго по RFC 8785 §3.2.2.3 (ECMAScript `Number.prototype.toString()`):
     - `is_nan($value) || is_infinite($value)` → `throw new InvalidArgumentException('Non-finite float is not valid in JCS.')`.
     - `$value == 0.0` (включая `-0.0`) → `'0'`.
     - Вычислить кратчайшее десятичное представление IEEE 754 binary64 (в PHP 8.5 `serialize_precision = -1` / `json_encode($value)` использует алгоритм Ryu/dtoa для кратчайшей мантиссы; разбить на знак, значащие цифры `digits` и десятичный показатель `exp`, где число равно `sign * 0.<digits> * 10^exp` или `digits * 10^k`, и отформатировать строго по шагам ES2015 §7.1.12.1:
       - если `k <= n <= 21` → `digits` + `(n - k)` нулей без десятичной точки (например `1e20` → `'100000000000000000000'`);
       - если `0 < n <= 21` и `n < k` → `substr(digits, 0, n) . '.' . substr(digits, n)` (например `333333333.33333329` → `'333333333.3333333'`, `4.50` → `'4.5'`);
       - если `-6 < n <= 0` → `'0.' . str_repeat('0', -$n) . digits` (например `0.000001` → `'0.000001'`, `2e-3` → `'0.002'`);
       - иначе (`n <= -6` или `n > 21`) → экспоненциальная запись: `digits[0]` (+ `.` + `substr(digits, 1)` если `k > 1`) + `'e'` + (`n - 1 >= 0 ? '+' : '-'`) + `abs(n - 1)` без ведущих нулей (например `1e21` → `'1e+21'`, `0.0000001` → `'1e-7'`, `1E30` → `'1e+30'`).
     - Обязательно прогнать на всех golden-векторах RFC 8785 Appendix B!
  4. **`string`** → RFC 8785 §3.2.2.2:
     - Обязательно проверять валидный UTF-8 (`mb_check_encoding($value, 'UTF-8')`).
     - Экранировать `"` (`\"`), `\` (`\\`), `0x08` (`\b`), `0x09` (`\t`), `0x0A` (`\n`), `0x0C` (`\f`), `0x0D` (`\r`), остальные управляющие `0x00..0x1F` как `\u00xx` в нижнем регистре hex; остальные Unicode-символы (`>= 0x20`, включая `/`, кириллицу, эмодзи) выводить без лишнего экранирования (как в RFC 8785 §3.2.2.2).
  5. **`array`** → только JSON-массив:
     - Если передан не-список (`! array_is_list($value)`), бросать `InvalidArgumentException('JCS requires stdClass for JSON objects, not associative PHP arrays.')` чтобы исключить случайную передачу `json_decode($body, true)`!
     - Вернуть `'[' . implode(',', array_map(self::canonicalize(...), $value)) . ']'`.
  6. **`stdClass`** → JSON-объект:
     - Извлечь свойства через `get_object_vars($value)`.
     - Отсортировать ключи через `uksort($props, self::compareUtf16(...))`, где `compareUtf16(string $a, string $b): int` сравнивает `strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'))`.
     - Вернуть `'{' . implode(',', ...) . '}'`.

### Шаг 2. Создать `packages/wire/src/Server/InputFingerprint.php`
Реализовать `final readonly class InputFingerprint` по `S02` §4.2:
1. Константа `public const string JCS_V1_PREFIX = 'jcs-sha256-v1:';`.
2. Свойства `public string $jcsV1`, `public string $legacyV0`.
3. Фабрика `public static function forWireEnvelope(string $operationId, object $rawEnvelope, array $assocEnvelope): self`:
   - Формирует `stdClass` ровно из 4 полей (`operation`, `scope`, `payload`, `expected_revision`), беря `scope`, `payload`, `expected_revision` из `$rawEnvelope` (сохраняя `stdClass` vs `array`!):
     ```php
     $jcsObject = (object) [
         'operation' => $operationId,
         'scope' => $rawEnvelope->scope ?? null,
         'payload' => $rawEnvelope->payload ?? null,
         'expected_revision' => $rawEnvelope->expected_revision ?? null,
     ];
     ```
   - Вычисляет `$jcsV1 = self::JCS_V1_PREFIX . hash('sha256', JsonCanonicalizer::canonicalize($jcsObject))`.
   - Вычисляет `$legacyV0` строго по исторической формуле `WireKernel.php:157-172` поверх `$assocEnvelope` (для бессрочного dual-read).
4. Метод `public function matchesStored(string $storedHash): bool`:
   - Если `str_starts_with($storedHash, self::JCS_V1_PREFIX)` → `hash_equals($this->jcsV1, $storedHash)`.
   - Иначе (legacy 64-hex) → `hash_equals($this->legacyV0, $storedHash)`.
   - **Никаких** проверок срока годности/30-дневного отключения legacy-верификатора!
5. Метод `public function forStorage(bool $writeJcsV1 = true): string`: возвращает `$writeJcsV1 ? $this->jcsV1 : $this->legacyV0`.
6. Метод `public function forActor(string $accountId): self` (для `Government` `ReviewerPreparation`):
   - Возвращает производный `InputFingerprint`:
     - `jcsV1`: `self::JCS_V1_PREFIX . hash('sha256', $accountId . "\0" . $this->jcsV1)`
     - `legacyV0`: `hash('sha256', $accountId . "\0" . $this->legacyV0)`
   - Это гарантирует, что: (a) новая запись в `vetting_approval_intents.input_hash` имеет валидный формат `jcs-sha256-v1:<64-hex>` (78 символов, проходит CHECK `T10`), и (b) на replay старая запись с 64-hex `hash('sha256', $accountId . "\0" . $legacyV0)` проходит `matchesStored()` без ложного `409 idempotency_conflict`!

### Шаг 3. Обновить `OperationRequest.php`, `StoredOutcome.php` и `WireKernel.php`
1. `packages/wire/src/Server/OperationRequest.php`:
   - Добавить опциональный параметр в конец конструктора: `public ?InputFingerprint $fingerprint = null`.
2. `packages/wire/src/Server/StoredOutcome.php`:
   - Добавить метод `public function matchesFingerprint(InputFingerprint $fingerprint): bool { return $fingerprint->matchesStored($this->inputHash); }`.
3. `packages/wire/src/Server/WireKernel.php`:
   - При парсинге `$body` (`L55-61`): вызывать `JsonCanonicalizer::parseStrict($body)` внутри `try/catch`:
     - при ошибке дублирующегося ключа → вернуть `ErrorCode::Invalid` с деталью `[['pointer' => $pointer, 'reason' => 'json.duplicate_key']]` (предварительно аккуратно извлечь `operation_id`/`correlation_id` если тело было синтаксически JSON);
     - при синтаксической ошибке JSON → как прежде `ErrorCode::Invalid` с `[['pointer' => '', 'reason' => 'json.malformed']]`.
   - После валидации по request-схеме (`L62-67`): вычислить `$fingerprint = InputFingerprint::forWireEnvelope($op->id, $json, $envelope)` и `$hash = $fingerprint->forStorage()` (формат `jcs-sha256-v1:<64-hex>`).
   - Передать `$fingerprint` в `new OperationRequest(..., fingerprint: $fingerprint)`.
   - В `dispatch()` (`L117`) и в `observeReplay` ветке (если добавлена в `T03`): заменить `hash_equals($stored->inputHash, $hash)` на `$stored->matchesFingerprint($fingerprint)` (или `$fingerprint->matchesStored($stored->inputHash)`).
   - В `remember(...)` (`L129`, `L148`) сохранять `$fingerprint->forStorage()` (`jcs-sha256-v1:<64-hex>`).
   - Публичный метод `inputHash(Operation $op, array $envelope): string` сохранить для обратной совместимости внешних тестов (вызывающих его напрямую), либо дополнить `inputFingerprint(Operation $op, object $rawEnvelope, array $assocEnvelope): InputFingerprint`. Задокументировать, что `inputHash(Operation, array)` возвращает legacy v0, а основной путь `handle()` использует `InputFingerprint`.

### Шаг 4. Обновить dual-read и `actorHash` в 4 модулях-владельцах
1. `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`:
   - В `assertBinding()` (`L167-174`) и вызовах (`L97`, `L113`): добавить опциональный `?InputFingerprint $fingerprint = null`; сравнивать через `$fingerprint !== null ? $fingerprint->matchesStored($storedHash) : hash_equals($storedHash, $hash)`.
   - Новые вставки в `ai_run_request_admissions` (`L108`) автоматически получат `$hash` в формате `jcs-sha256-v1:<64-hex>`.
2. `modules/moderation/Moderation/src/Application/Boundary/CommandAdmission.php`:
   - В `admit()` (`L29`): заменить `! hash_equals($existing->input_hash, $hash)` на `$request->fingerprint !== null ? ! $request->fingerprint->matchesStored($existing->input_hash) : ! hash_equals($existing->input_hash, $hash)`.
3. `modules/platform/Platform/src/Presentation/Internal/PolicyIntentHandlers.php`:
   - В `prepareAcquire()` (`L44`): заменить `! hash_equals($stored->inputHash, $hash)` на `$request->fingerprint !== null ? ! $request->fingerprint->matchesStored($stored->inputHash) : ! hash_equals($stored->inputHash, $hash)`.
4. `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php`:
   - Заменить логику `actorHash($initial, $hash)` (`L57`, `L77`, `L308-311`) на работу через `InputFingerprint`:
     - Хелпер `private function actorFingerprint(array $observation, OperationRequest $request, string $wireHash): InputFingerprint`: если `$request->fingerprint !== null`, вернуть `$request->fingerprint->forActor($observation['actor']['account_id'])`; иначе (fallback для прямых unit-вызовов без `WireKernel`) построить `InputFingerprint` из `$wireHash` (если `$wireHash` начинается с `jcs-sha256-v1:`, `jcsV1 = 'jcs-sha256-v1:' . hash('sha256', $accountId . "\0" . $wireHash)`, иначе `legacyV0 = hash('sha256', $accountId . "\0" . $wireHash)`).
     - В `L57`: `! $actorFp->matchesStored($existing->input_hash)` → `throw new WireException(ErrorCode::IdempotencyConflict)`.
     - В `L77`: `'input_hash' => $actorFp->forStorage()`.

### Шаг 5. Создать golden-векторы и тесты
1. `packages/wire/tests/Fixtures/jcs-vectors.json`:
   - Включить все официальные golden-векторы из `S02` §4.3 (RFC 8785 Appendix B):
     - различие `{}` vs `[]` (разные канонические строки и разные `jcsV1` хеши);
     - числа: `-0.0` → `0`, `1e20` → `100000000000000000000`, `1e21` → `1e+21`, `0.000001` → `0.000001`, `0.0000001` → `1e-7`, `333333333.33333329` → `333333333.3333333`, `1E30` → `1e+30`, `4.50` → `4.5`, `2e-3` → `0.002`, `0.000000000000000000000000001` → `1e-27`, `1e-6` → `0.000001`, `1e-7` → `1e-7`;
     - UTF-16BE порядок ключей из RFC 8785 §3.2.3: `"\r"`, `"1"`, `"€"` (`U+20AC`), `"\u{1F600}"` (`U+D83D 0xDE00`), `"\u{FB33}"` (`U+FB33`) — `U+1F600` строго перед `U+FB33`;
     - строковое экранирование управляющих символов `0x00..0x1F` (`\b`, `\t`, `\n`, `\f`, `\r`, `\u000b`, `\u001f`) и неэкранированный `/`, Unicode;
     - дублирующиеся ключи (`{"a":1,"a":2}`, `{"a":1,"\u0061":2}`, вложенный `{"x":{"k":1,"k":2}}`) → отказ.
2. `packages/wire/tests/CanonicalFingerprintTest.php`:
   - Покрыть все векторы из `jcs-vectors.json`.
   - Покрыть `InputFingerprint::matchesStored()` (legacy v0 match/mismatch, JCS v1 match/mismatch, `forActor()` mixed-version replay).
   - Покрыть отказ `JsonCanonicalizer::canonicalize()` на `NAN`/`INF` и ассоциативном PHP-массиве.
3. `packages/wire/tests/KernelTest.php`:
   - Добавить тесты: новые команды сохраняют `jcs-sha256-v1:<64-hex>`; предзаписанный `StoredOutcome` с legacy 64-hex успешно переигрывается (`Edufy-Idempotent-Replay: true`) без `409`; изменённый payload (`{}` вместо `[]` или другое поле) возвращает `409 idempotency_conflict`; дублирующиеся ключи в теле возвращают `422 invalid` (`json.duplicate_key`).
4. `tools/tests/wire-fingerprint-compatibility.php`:
   - Запустить проверку golden-векторов, `WireKernel` dual-read/write, а также live PostgreSQL 16 проверку вставки `jcs-sha256-v1:<64-hex>` и mixed-version replay для `wire_commands`, `ai_run_request_admissions`, `mod_wire_admissions`, `vetting_approval_intents` (проверяя, что CHECK-ограничения из `T10` принимают оба формата, а `Government` `ReviewerPreparation` проходит mixed-version replay).

### Шаг 6. Зафиксировать `canonical_metadata_deltas` для барьера `T25`
В `plan/core-ench/evidence/T19.json` записать:
```json
[
  {
    "target_barrier": "T25",
    "kind": "wire_jcs_compatibility_verification",
    "reason": "WireKernel and 4 owners switched to jcs-sha256-v1 writer with permanent legacy 64-hex dual-read",
    "commands": [
      "php tools/tests/wire-fingerprint-compatibility.php"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - Все существующие тесты `packages/wire/tests/KernelTest.php` (авторизация, валидация схем, replay, `409 idempotency_conflict`, `409 command_in_progress` из `T03`).
  - Контурные тесты владельцев (`RunRequestWireTest`, `ReviewerPreparationOwnerTest`, `WireDurabilityTest`).
- **Намеренно обновляются:**
  - `packages/wire/tests/KernelTest.php`: если в существующем тесте проверяется точный формат `StoredOutcome::$inputHash` как 64-hex — обновить ожидание на `jcs-sha256-v1:<64-hex>` и добавить явный тест на legacy 64-hex replay.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T19

# 1. Сквозной тест совместимости JCS v1 и legacy 64-hex
php tools/tests/wire-fingerprint-compatibility.php \
  2>&1 | tee storage/hybrid/modernization/T19/wire-fingerprint-compatibility.log

# 2. PHPUnit пакета packages/wire (CanonicalFingerprintTest + KernelTest)
tools/bin/suite commerce Billing unit --filter='CanonicalFingerprintTest|KernelTest' \
  2>&1 | tee storage/hybrid/modernization/T19/wire-unit.log

# 3. Затронутые owner feature-тесты
tools/bin/suite ai AiCore integration --filter=RunRequestWireTest \
  2>&1 | tee storage/hybrid/modernization/T19/ai-run-request-wire.log
tools/bin/suite government Government integration --filter=ReviewerPreparationOwnerTest \
  2>&1 | tee storage/hybrid/modernization/T19/gov-reviewer-prep.log
tools/bin/suite moderation Moderation integration --filter=CommandAdmission \
  2>&1 | tee storage/hybrid/modernization/T19/mod-command-admission.log
tools/bin/suite platform Platform integration --filter=PolicyIntent \
  2>&1 | tee storage/hybrid/modernization/T19/platform-policy-intent.log

# 4. Валидация write_scope и квитанции
php tools/bin/plan-check --verify-diff T19 \
  2>&1 | tee storage/hybrid/modernization/T19/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T19 \
  2>&1 | tee storage/hybrid/modernization/T19/plan-check-evidence.log
```

(Если `packages/wire/tests/` запускается отдельным PHPUnit-вызовом в контейнере `tools`, дополнительно выполнить `php packages/wire/vendor/bin/phpunit` или соответствующий запуск из `tools/tests/wire-fingerprint-compatibility.php` и записать вывод в `storage/hybrid/modernization/T19/wire-phpunit.log`.)

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`.
- Все golden-векторы RFC 8785 Appendix B и UTF-16BE сортировки зелёные.
- Mixed-version replay (legacy 64-hex в БД → новый код `T19`) возвращает `200`/`202` с `Edufy-Idempotent-Replay: true` во всех 4 владельцах и в `WireKernel`.

## 7. Совместимость и безопасный откат

- **Rolling-upgrade совместимость:**
  - `T10` уже расширил все колонки БД до `varchar(96)` и разрешил оба формата в `CHECK`.
  - Во время выкладки `T19` новые экземпляры умеют читать и старые 64-hex, и новые `jcs-sha256-v1:` записи.
  - Legacy-верификатор остаётся бессрочным (не удаляется автоматически через 30 дней, поскольку незавершённые обязательства могут жить дольше базового окна retention).
- **Безопасный откат:**
  - Если требуется временно прекратить запись `jcs-sha256-v1:`, достаточно переключить `forStorage(writeJcsV1: false)` (или откатить коммит `T19` с сохранением Expand DDL из `T10`). Однако при откате коммита `T19` целиком старые реплики не смогут сопоставить уже записанные `jcs-sha256-v1:` строки; поэтому предпочтительный аварийный откат — сохранение dual-read кода и выключение флага записи `jcs-sha256-v1`.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T19.json` заполнить `reviewer_traps_verified`:

1. **Сохранение различия `{}` и `[]`:** в `JsonCanonicalizer` передаётся результат `json_decode($body, false)` (`stdClass` / `list`), а не ассоциативный массив из `json_decode($body, true)`; `{}` и `[]` дают разные `jcsV1` хеши.
2. **UTF-16BE сортировка ключей (RFC 8785 §3.2.3):** ключи сортируются через `mb_convert_encoding(..., 'UTF-16BE', 'UTF-8')` + `strcmp`, подтверждено тестом `"\u{1F600}"` строго перед `"\u{FB33}"`.
3. **ES2015 числовые векторы Appendix B:** `-0.0`, `1e20`, `1e21`, `0.000001`, `0.0000001`, `333333333.33333329`, `1E30`, `4.50`, `2e-3` канонизируются побайтово точно по RFC 8785.
4. **Запрет дублирующихся ключей JSON:** `{"a":1,"a":2}` и escape-дубли `{"a":1,"\u0061":2}` отклоняются с `422 invalid` (`json.duplicate_key`).
5. **Бессрочный dual-read без 30-дневного TTL:** `InputFingerprint::matchesStored()` не имеет привязки ко времени/дате отключения legacy-верификатора.
6. **`Government` `ReviewerPreparation` `actorHash`:** новые записи пишутся в формате `jcs-sha256-v1:<64-hex>` (проходят CHECK `T10`), а legacy 64-hex `vetting_approval_intents` успешно проходят replay без ложного `409`.
7. **Независимые хеши не затронуты:** `bil_reservations.request_hash`, `ai_tasks.request_hash`, K2 `prepare_input_hash`, `mod_held_review_decisions.content_hash` не изменялись.
