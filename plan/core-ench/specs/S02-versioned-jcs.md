# S02: Версионная канонизация RFC 8785 (JCS) и безопасная миграция `input_hash`

> **Применяется к задачам:** `T10` (Expand DDL), `T19` (Dual-Read + JCS Writer)
> **Реальные исходники (`6503d7ba6`):**
> - `packages/wire/src/Server/WireKernel.php:154-173`
> - `plan/core-ench/inventory/hash-stores.json` (14 миграций по 9 владельцам)
> - `modules/government/Government/src/Application/Vetting/ReviewerPreparation.php` (`actorHash`)
> - `modules/ai/AiCore/src/Presentation/Internal/RunRequestsHandlers.php`
> - `modules/moderation/Moderation/src/Application/Boundary/CommandAdmission.php`
> - `modules/platform/Platform/src/Presentation/Internal/PolicyIntentHandlers.php`

## 1. Почему текущий `WireKernel::inputHash()` небезопасен и почему нельзя просто добавить префикс

1. **Потеря типов JSON:** `WireKernel.php:56` декодирует тело как `json_decode($body, true)`. В PHP JSON `{}` и `[]` оба превращаются в `[]` (`array_is_list([]) === true`), а `1.0` и `1` не различаются, сортировка `ksort()` идёт по UTF-8 байтам вместо UTF-16 code units (RFC 8785 §3.2.3).
2. **Ограничение БД (`char(64)` + CHECK `^[0-9a-f]{64}$`):** во всех 9 владельцах (`A, B, F, G, I, M, N, P, S`) колонка `input_hash` (а в `Government` — и производный `actor_hash`) объявлена как `char(64)` с CHECK-ограничением на ровно 64 hex-символа! Запись строки `jcs-sha256-v1:<64-hex>` (78 символов) немедленно упадёт с `SQLSTATE 22001` / `23514` без предварительной Expand-миграции (`T10`)!

## 2. Формат версионного отпечатка (`InputFingerprint`)

| Версия | Формат | Регулярное выражение | Назначение |
|---|---|---|---|
| Legacy v0 | `<64 lowercase hex>` | `/^[0-9a-f]{64}$/D` | Исторические записи до T19 (поддержка dual-read БЕЗ срока автоудаления!) |
| JCS v1 | `jcs-sha256-v1:<64 lowercase hex>` | `/^jcs-sha256-v1:[0-9a-f]{64}$/D` | Новый канонический формат RFC 8785 (длина ровно 78 символов; запас колонки `varchar(96)`) |

### Состав хешируемого объекта (не меняется относительно `WireKernel.php:154`)
Включает строго 4 поля:
- `operation` (`string`)
- `scope` (исходный JSON-объект из `json_decode($body, false)` — сохраняя `stdClass` vs `array`!)
- `payload` (исходный JSON-объект из `json_decode($body, false)`)
- `expected_revision` (исходное значение или `null`)

Как и прежде, **исключены**: `operation_id`, `correlation_id`, `causation_id`, `actor_credential`, `reason`.

## 3. Этап 1 (`T10`): Expand-миграция хранилищ отпечатков

### Какие таблицы расширяются (строго по `plan/core-ench/inventory/hash-stores.json`)
- Все owner wire command tables (`*_wire_commands` у `A, B, F, G, I, M, N, P, S`): колонка `input_hash`
- `ai.ai_run_request_admissions`: `input_hash`
- `moderation.mod_wire_admissions` / `mod_held_review_admissions`: `input_hash`
- `government`: `input_hash` в wire commands и производный `actor_hash` (проверить точное имя таблицы/колонки в `ReviewerPreparation.php` и миграциях `G`)
- `platform`: `lifecycle_commands.input_hash`, `platform_wire_commands.input_hash`

### Какие таблицы НЕЛЬЗЯ трогать в `T10`
- `commerce.bil_reservations.request_hash` (независимый доменный хеш резерва)
- `ai.ai_tasks.request_hash` (независимый доменный хеш задачи)
- `files.att_prepared_attachments.prepare_input_hash` / `request_hash` (независимый K2 хеш)
- `moderation.mod_held_review_decisions.content_hash` (хеш контента, не wire envelope)

### Эталонный DDL паттерн Expand-миграции (`2026_11_30_000300_expand_wire_fingerprints.php`)

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Найти и удалить старый CHECK только на input_hash, сохраняя все остальные CHECK-ограничения таблицы!
        DB::statement(<<<'SQL'
            DO $$
            DECLARE
                r record;
            BEGIN
                FOR r IN
                    SELECT conname
                    FROM pg_constraint
                    WHERE conrelid = 'bil_wire_commands'::regclass
                      AND contype = 'c'
                      AND pg_get_constraintdef(oid) LIKE '%input_hash%'
                LOOP
                    EXECUTE format('ALTER TABLE bil_wire_commands DROP CONSTRAINT %I', r.conname);
                END LOOP;
            END $$;
        SQL);

        DB::statement('ALTER TABLE bil_wire_commands ALTER COLUMN input_hash TYPE varchar(96) USING btrim(input_hash)');
        DB::statement(<<<'SQL'
            ALTER TABLE bil_wire_commands
            ADD CONSTRAINT bil_wire_commands_input_hash_format_check
            CHECK (input_hash ~ '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$') NOT VALID
        SQL);
        DB::statement('ALTER TABLE bil_wire_commands VALIDATE CONSTRAINT bil_wire_commands_input_hash_format_check');
    }

    public function down(): void
    {
        // Rollback НЕ обрезает существующие jcs-sha256-v1 записи — запрещено разрушать данные при откате.
    }
};
```

> **Почему `ADD CONSTRAINT ... NOT VALID` + `VALIDATE CONSTRAINT`:** избегает длительной `ACCESS EXCLUSIVE` блокировки на существующих данных (Expand/Contract). `USING btrim(input_hash)` снимает хвостовые пробелы `char(64)` при преобразовании в `varchar(96)`.

## 4. Этап 2 (`T19`): Реализация `JsonCanonicalizer` (RFC 8785) и `InputFingerprint`

### 4.1. Критические требования RFC 8785 (JCS)

1. **Сохранение различия `{}` и `[]`:** передавать в `JsonCanonicalizer::canonicalize(mixed $value)` результат `json_decode($rawBody, false, 512, JSON_THROW_ON_ERROR)` (где JSON-объект = `stdClass`, JSON-массив = `list<mixed>`).
2. **Запрет дублирующихся ключей в сыром JSON:** стандартный `json_decode()` молча перезаписывает дублирующиеся ключи объекта (`{"a":1,"a":2}`). Перед канонизацией выполнить лёгкий лексический/парсерный проход или проверку дубликатов ключей в `JsonCanonicalizer::parseStrict(string $rawJson)` и отклонять дубли с `ErrorCode::Invalid` (`json.duplicate_key`).
3. **Сортировка ключей объектов по UTF-16 code units (RFC 8785 §3.2.3):**
   В PHP `strcmp()` сравнивает UTF-8 байты, что **НЕВЕРНО** для символов вне BMP (`U+10000..U+10FFFF` vs `U+E000..U+FFFF`: в UTF-8 суррогаты выше BMP идут после `U+FFFF`, а в UTF-16 суррогатная пара `0xD800..0xDFFF` идёт **ДО** `0xE000`!).

```php
// packages/wire/src/Server/JsonCanonicalizer.php
private static function compareUtf16(string $a, string $b): int
{
    $ua = mb_convert_encoding($a, 'UTF-16BE', 'UTF-8');
    $ub = mb_convert_encoding($b, 'UTF-16BE', 'UTF-8');

    return strcmp($ua, $ub);
}
```

4. **Сериализация чисел по ES2015 / RFC 8785 §3.2.2.3:**
   - `NAN` / `INF` / `-INF` → бросать `InvalidArgumentException`.
   - `-0.0` → `'0'`.
   - Целые `int` → `(string) $value`.
   - `float`: если `$value == 0.0` → `'0'`. Иначе использовать форматирование по правилам ECMAScript `Number.prototype.toString()` (без лишней дробной части `.0`, экспонента только при `|x| < 1e-6` или `|x| >= 1e21`, без ведущего `+` в отрицательной экспоненте, со знаком `+` в положительной `e+21`, без ведущих нулей в экспоненте). Проверить на всех официальных golden-векторах RFC 8785 Appendix B!
5. **Строки (RFC 8785 §3.2.2.2):** `json_encode($str, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)`, с приведением управляющих символов `0x00..0x1F` к `\b`, `\t`, `\n`, `\f`, `\r` или `\u00xx` (в нижнем регистре hex).

### 4.2. Dual-Read и переключение Writer (`InputFingerprint`)

```php
// packages/wire/src/Server/InputFingerprint.php
final readonly class InputFingerprint
{
    public const JCS_V1_PREFIX = 'jcs-sha256-v1:';

    public function __construct(
        public string $jcsV1,
        public string $legacyV0,
    ) {}

    public function matchesStored(string $storedHash): bool
    {
        if (str_starts_with($storedHash, self::JCS_V1_PREFIX)) {
            return hash_equals($this->jcsV1, $storedHash);
        }

        return hash_equals($this->legacyV0, $storedHash);
    }

    public function forStorage(bool $writeJcsV1 = true): string
    {
        return $writeJcsV1 ? $this->jcsV1 : $this->legacyV0;
    }
}
```

### 4.3. Обязательные golden-векторы в `packages/wire/tests/Fixtures/jcs-vectors.json`
- `{}` vs `[]` дают **разные** `jcsV1` хеши.
- Числа: `-0.0` → `0`, `1e20` → `100000000000000000000`, `1e21` → `1e+21`, `0.000001` → `0.000001`, `0.0000001` → `1e-7`, `333333333.33333329` → `333333333.3333333`, `1E30` → `1e+30`, `4.50` → `4.5`, `2e-3` → `0.002`.
- UTF-16 порядок ключей из RFC 8785 §3.2.3: `"\r"`, `"1"`, `"€"` (`U+20AC`), `"\u{1F600}"` (`U+D83D 0xDE00`), `"\u{FB33}"` (`U+FB33`) — эмодзи `U+1F600` обязан идти **ПЕРЕД** `U+FB33`!
- Дублирующиеся ключи `{"a":1,"a":2}` отклоняются на входе.
- Mixed-version replay: строка в БД с legacy 64-hex успешно сопоставляется на replay и НЕ вызывает `409 idempotency_conflict`; строка с `jcs-sha256-v1:` сопоставляется по JCS; изменённый payload возвращает `409 idempotency_conflict`.

## 5. Чеклист ловушек ревьюера
- [ ] `T10` сохраняет все прочие `CHECK`-ограничения таблиц (удаляет только `CHECK` на `input_hash`/`actor_hash`).
- [ ] `T10` не трогает `bil_reservations.request_hash`, `ai_tasks.request_hash`, K2 `prepare_input_hash`.
- [ ] `T19` передаёт в `JsonCanonicalizer` объект из `json_decode($body, false)`, а не assoc-массив.
- [ ] UTF-16BE сортировка и RFC 8785 Appendix B числовые векторы покрыты `CanonicalFingerprintTest`.
- [ ] Legacy verifier не имеет жёсткого 30-дневного самоуничтожения (незавершённые обязательства могут жить дольше retention).
- [ ] `Government` `ReviewerPreparation` (и производный `actorHash`) обновлён и протестирован на mixed-version replay.
