# S07: PostgreSQL 16 `SECURITY DEFINER` Hardening, `pg_proc` Gate и Role-Level Timeouts

> **Применяется к задачам:** `T02` (`SECURITY DEFINER` + K1 TX + `pg_proc` gate), `T09` (`student` BFF в бюджете + role-level timeouts)
> **Закрытое решение:** `D08` (`plan/core-ench/decisions.md`)
> **Реальные исходники (`6503d7ba6`):**
> - `tools/bin/db:159-233, 279-906, 912-1203, 1345-1562, 1689-1787`
> - `plan/core-ench/inventory/sql-functions.json:1-1193` (148 деклараций, 34 `SECURITY DEFINER`, 19 `needs_pg_temp_hardening = true`)
> - `architecture/manifests/resource-budgets.json:1-598` (`process_allocations`, `deadlines_ms:539-549`)
> - `tools/tests/k1-canonical-reference.php:96-110` (`L104`)
> - `tools/tests/k2-binding.php:112-128` (`L125`)
> - `tools/tests/recipient-reconciliation.php:100-150`
> - `tools/tests/db-connection-hygiene.php:1-55`
> - `packages/runtime/src/Database/ConnectionHygiene.php:19-54`

---

## 1. Транзакционная установка K1 (`tools/bin/db:857-906`)

### Дефект снимка `6503d7ba6`
В отличие от `installBinding()` (K2, `tools/bin/db:919,1110`), который выполняется внутри `$db->beginTransaction() ... $db->commit()`, функция `installCanonicalReference()` (K1, `tools/bin/db:857-906`) выполняет `CREATE OR REPLACE FUNCTION`, `ALTER FUNCTION ... OWNER TO identity_k1`, `REVOKE ALL ... FROM PUBLIC` и `GRANT EXECUTE` **в autocommit-режиме**!

Если процесс упадёт между `CREATE OR REPLACE FUNCTION` (`L866`) и `REVOKE ALL ... FROM PUBLIC` (`L895`), функция `identity.assert_canonical_reference_v1` останется в базе с `PUBLIC EXECUTE`!

### Требуемое исправление в `installCanonicalReference(\PDO $db)`
Обернуть весь блок DDL/DCL (`L865-904`) в единую транзакцию с `try / catch` откатом:

```php
$db->beginTransaction();
try {
    $db->exec('GRANT USAGE ON SCHEMA identity TO identity_k1');
    $db->exec(<<<SQL
CREATE OR REPLACE FUNCTION identity.assert_canonical_reference_v1(account_id uuid)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS \$body\$
...
\$body\$;
SQL);
    $db->exec('ALTER FUNCTION identity.assert_canonical_reference_v1(uuid) OWNER TO identity_k1');
    $db->exec('REVOKE ALL ON FUNCTION identity.assert_canonical_reference_v1(uuid) FROM PUBLIC');
    foreach (k1Allowlist() as $runtime) {
        $db->exec('GRANT USAGE ON SCHEMA identity TO '.ident($runtime));
        $db->exec('GRANT EXECUTE ON FUNCTION identity.assert_canonical_reference_v1(uuid) TO '.ident($runtime));
    }
    $members = $db->prepare('SELECT g.rolname FROM pg_auth_members m JOIN pg_roles g ON g.oid = m.roleid JOIN pg_roles u ON u.oid = m.member WHERE u.rolname = ?');
    $members->execute(['identity_k1']);
    foreach ($members->fetchAll(\PDO::FETCH_COLUMN) as $granted) {
        $db->exec('REVOKE '.ident((string) $granted).' FROM identity_k1');
    }
    $db->commit();
} catch (\Throwable $error) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    throw $error;
}
```

---

## 2. Закалка `search_path` для всех `SECURITY DEFINER` функций (`T02`)

### Почему `SET search_path = pg_catalog` без `pg_temp` небезопасно в PostgreSQL 16
В PostgreSQL, если `pg_temp` **не указан явно** в `search_path`, он автоматически подставляется **ПЕРЕД** `pg_catalog` (на позицию 0)! Хотя `tools/bin/db` отзывает `TEMPORARY` на базе у runtime-ролей, официальная рекомендация PostgreSQL 16 (CVE-2018-1058, раздел *Writing SECURITY DEFINER Functions Safely*) требует **явно ставить `pg_temp` последним** в `search_path`:
- `SET search_path = pg_catalog, pg_temp` — для функций с полностью квалифицированными именами объектов;
- `SET search_path = pg_catalog, integration, pg_temp` — для 15 транспортных функций схемы `integration` (и новой `consumer_diagnostics_v1()` из `S06`).

### 2.1. Полный реестр функций, требующих закалки (из `plan/core-ench/inventory/sql-functions.json`)

#### A. В `tools/bin/db` (3 функции `needs_pg_temp_hardening = true` + 15 функций `integration.*`)
1. `tools/bin/db:737` — `integration.reconcilerecipients(text, text, integer, text[], boolean)`:
   `SET search_path = pg_catalog` → **`SET search_path = pg_catalog, pg_temp`**
2. `tools/bin/db:871` — `identity.assert_canonical_reference_v1(uuid)`:
   `SET search_path = pg_catalog` → **`SET search_path = pg_catalog, pg_temp`**
3. `tools/bin/db:928` — `files.commit_binding_v1(uuid, integer)`:
   `SET search_path = pg_catalog` → **`SET search_path = pg_catalog, pg_temp`**
4. 15 функций `integration.*` (`regconsumer`, `appendevt` ×3, `claimdelivery`, `lockdelivery`, `ackdelivery` ×2, `releasedelivery`, `retrydelivery` ×2, `quarantine`, `replaydelivery`, `reclaimdelivery`, `retirerecipient`):
   `SET search_path = integration, pg_temp` → **`SET search_path = pg_catalog, integration, pg_temp`** (гарантирует, что `pg_catalog` стоит первым, `pg_temp` — последним!).

#### B. 16 миграционных `SECURITY DEFINER` функций + 2 функции `AiCore` — через 5 новых upgrade-миграций

> **Запрещено** переписывать уже применённые исторические миграции `2026_10_*` / `2026_11_07_*`! Все изменения вносятся **5 новыми upgrade-миграциями с УНИКАЛЬНЫМИ basename** (Laravel `Migrator::getMigrationFiles()` индексирует миграции по имени файла, поэтому внутри `apps/school` три модуля `SchoolOrg`, `Contingent`, `Journal` ОБЯЗАНЫ иметь разные имена файлов!) через `ALTER FUNCTION ... SET search_path = pg_catalog, pg_temp;`.

| # | Upgrade-миграция (уникальный basename!) | Функции (точные сигнатуры) |
|---|---|---|
| 1 | `modules/ai/AiCore/database/migrations/2026_11_30_000100_harden_ai_function_search_paths.php` *(не забыть `OwnerAdmission::require('ai.migrations.execute')`!)* | `ai.guard_ai_task_operation_identity()`, `ai.guard_ai_session_closure()` *(invoker-триггеры, ранее имели `SET search_path = pg_catalog` без `pg_temp`)* |
| 2 | `modules/government/Government/database/migrations/2026_11_30_000100_harden_government_function_search_paths.php` | `government.gov_jurisdiction_authority_begin()`, `government.gov_jurisdiction_authority_capture()` *(2 `SECURITY DEFINER`)* |
| 3 | `modules/school/SchoolOrg/database/migrations/2026_11_30_000101_harden_school_org_function_search_paths.php` | `school.org_school_capture_begin()`, `school.org_school_capture_row()`, `school.org_structure_capture_begin()`, `school.org_structure_capture_row()` *(4 `SECURITY DEFINER`)* |
| 4 | `modules/school/Contingent/database/migrations/2026_11_30_000102_harden_contingent_function_search_paths.php` | `school.idt_enrollment_capture_begin()`, `school.idt_enrollment_capture_row()`, `school.idt_staff_capture_begin()`, `school.idt_staff_capture_row()`, `school.idt_document_capture_begin()`, `school.idt_document_capture_row()` *(6 `SECURITY DEFINER`)* |
| 5 | `modules/school/Journal/database/migrations/2026_11_30_000103_harden_journal_function_search_paths.php` | `school.jrn_reporting_capture_begin()`, `school.jrn_reporting_capture_row()`, `school.jrn_gia_capture_begin()`, `school.jrn_gia_capture_row()` *(4 `SECURITY DEFINER`)* |

**Итого:** 2 (Government) + 4 (SchoolOrg) + 6 (Contingent) + 4 (Journal) = **16 миграционных `SECURITY DEFINER` функций** + 2 функции `AiCore` + 3 в `tools/bin/db` (`reconcilerecipients`, `K1`, `K2`) = все **19** проблемных `SECURITY DEFINER` из `plan/core-ench/inventory/sql-functions.json` закрыты на 100%!

Пример upgrade-миграции (`modules/school/Journal/database/migrations/2026_11_30_000103_harden_journal_function_search_paths.php`):
```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array FUNCTIONS = [
        'school.jrn_reporting_capture_begin()',
        'school.jrn_reporting_capture_row()',
        'school.jrn_gia_capture_begin()',
        'school.jrn_gia_capture_row()',
    ];

    public function up(): void
    {
        foreach (self::FUNCTIONS as $signature) {
            DB::statement("ALTER FUNCTION {$signature} SET search_path = pg_catalog, pg_temp");
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $signature) {
            DB::statement("ALTER FUNCTION {$signature} SET search_path = pg_catalog");
        }
    }
};
```

> **Ловушка для `AiCore`:** в `modules/ai/AiCore/database/migrations/2026_10_16_150000_bind_native_run_operations.php:24` функция создавалась без квалификатора схемы (`CREATE OR REPLACE FUNCTION guard_ai_task_operation_identity()`), поэтому в модульных тестах (где схема может быть `public` или `ai` по `search_path`) безопаснее использовать неквалифицированное имя `guard_ai_task_operation_identity()` (которое резолвится через текущий `search_path` мигратора `ai`), либо `current_schema()`! Проверить и `up()`, и `down()` под `ai_migrator` и в модульных тестах `AiCore`.

---

## 3. Каталог `pg_proc` Gate в `tools/bin/db catalog` / `verify` и обновление тестов

### 3.1. Расширение `catalog(\PDO $db)` (`tools/bin/db:1359-1360`)

Добавить в SQL-запрос `out['functions']` поля `prosecdef` и `proconfig`:

```sql
SELECT
    n.nspname AS schema,
    p.proname AS name,
    pg_get_function_identity_arguments(p.oid) AS args,
    pg_get_userbyid(p.proowner) AS owner,
    p.prosecdef AS security_definer,
    COALESCE(array_to_json(p.proconfig)::text, '[]') AS config
FROM pg_proc p
JOIN pg_namespace n ON n.oid = p.pronamespace
WHERE n.nspname NOT IN ('pg_catalog','information_schema','pg_toast')
  AND n.nspname NOT LIKE 'pg_temp%'
  AND n.nspname NOT LIKE 'pg_toast_temp%'
  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = p.oid AND d.deptype = 'e')
ORDER BY 1, 2, 3
```

### 3.2. Правило `V7` в `verify(array $catalog)` (`tools/bin/db:1468-1491`)

Для каждой функции `$f` с `$f['security_definer'] === true`:
1. Распарсить `$config = json_decode($f['config'] ?? '[]', true)` и найти запись `search_path=...`.
2. Если `search_path` отсутствует → нарушение **`V7`**: `SECURITY DEFINER function missing explicit search_path`.
3. Разобрать элементы `search_path` (разделитель `,`, обрезать пробелы и кавычки):
   - Последний элемент **обязан** быть `'pg_temp'`.
   - Запрещено присутствие `'public'` или `'$user'`.
   - Все элементы, кроме `'pg_temp'`, обязаны входить в допустимый список:
     - для схемы `integration`: `['pg_catalog', 'integration']` (и `'pg_catalog'` либо первый, либо единственный перед `'integration'`),
     - для всех остальных схем: строго `['pg_catalog']` (т.е. `search_path=pg_catalog, pg_temp`).
4. Любое несоответствие добавляет нарушение `$add('V7', "{$f['schema']}.{$f['name']}({$f['args']})", ...)` и заставляет `tools/bin/db verify` вернуть `exit 1`.

### 3.3. Точечные обновления существующих ассертов (НЕ ПРОПУСТИТЬ!)

В снимке `6503d7ba6` пять строк **намеренно** проверяли старый формат `search_path=pg_catalog` **без** `pg_temp` и упадут сразу после закалки, если их не обновить синхронно:

| Файл | Строка | Было (`6503d7ba6`) | Должно стать (`T02`) |
|---|---|---|---|
| `tools/bin/db` | `L1699` | `json_decode($proc['config'] ?? 'null', true) === ['search_path=pg_catalog']` | `json_decode($proc['config'] ?? 'null', true) === ['search_path=pg_catalog, pg_temp']` |
| `tools/bin/db` | `L1719` | `str_contains($k1Config, 'search_path=pg_catalog') && ! str_contains($k1Config, 'pg_temp')` | Проверка точного значения `['search_path=pg_catalog, pg_temp']` (через `array_to_json(p.proconfig)` или строку `'{search_path=pg_catalog, pg_temp}'` / `'"search_path=pg_catalog, pg_temp"'` — **ВНИМАНИЕ:** в PG `text[]::text` при наличии запятой берёт элемент в двойные кавычки: `{"search_path=pg_catalog, pg_temp"}`! Поэтому безопаснее запрашивать `array_to_json(p.proconfig)::text` и сравнивать `json_decode(..., true) === ['search_path=pg_catalog, pg_temp']`!) |
| `tools/bin/db` | `L1759` | `str_contains($k2Config, 'search_path=pg_catalog') && ! str_contains($k2Config, 'pg_temp')` | Аналогично: `json_decode(..., true) === ['search_path=pg_catalog, pg_temp']` && `$truth($k2Definer)` |
| `tools/tests/k1-canonical-reference.php` | `L102-104` | `proconfig::text` + `! str_contains($config, 'pg_temp')` | `array_to_json(p.proconfig)::text` + `json_decode($config, true) === ['search_path=pg_catalog, pg_temp']` |
| `tools/tests/k2-binding.php` | `L119,125` | `proconfig::text` + `! str_contains($config, 'pg_temp')` | `array_to_json(p.proconfig)::text` + `json_decode($config, true) === ['search_path=pg_catalog, pg_temp']` |

> **Критическая ловушка PostgreSQL `text[]::text`:** для одного элемента без запятой `proconfig::text` выглядит как `{search_path=pg_catalog}`. Как только появляется запятая (`pg_catalog, pg_temp`), PostgreSQL форматирует `proconfig::text` как `{"search_path=pg_catalog, pg_temp"}` (с двойными кавычками!). Использование `array_to_json(p.proconfig)::text` + `json_decode(..., true)` полностью исключает баги парсинга PG-массивов!

### 3.4. Новый тест `tools/tests/db-function-security.php`
1. Проверить через `pg_proc`, что **0** `SECURITY DEFINER` функций (вне расширений) имеют отсутствующий `search_path`, не оканчиваются на `pg_temp`, или содержат `public`/`$user`.
2. Проверить **негативный контроль** на одноразовой БД: создать временную небезопасную `SECURITY DEFINER` функцию (`SET search_path = pg_catalog` без `pg_temp` и ещё одну без `SET search_path`), прогнать `tools/bin/db catalog` + `verify` и убедиться, что `verify` падает с `exit 1` и правилом `V7`, после чего удалить пробные функции и убедиться, что `verify` возвращает `exit 0`.
3. Проверить в коде `tools/bin/db`, что `installCanonicalReference()` выполняется в транзакции (`beginTransaction` / `commit`).

---

## 4. Бюджет `student` BFF и Role-Level Timeouts PostgreSQL (`T09`)

### 4.1. Обновление `architecture/manifests/resource-budgets.json`

1. Добавить `student` BFF в `process_allocations` (по аналогии с `admin` на `L491-510`, `connection_cap = 0`, так как `student` BFF не имеет собственной схемы и не подключается к БД):
```json
    {
      "runtime": "student",
      "process": "http",
      "replicas": 1,
      "max_concurrent_processes": 2,
      "connections_per_process": 0,
      "connection_cap": 0,
      "php_memory_mb": 128,
      "status": "hypothesis_unmeasured"
    },
    {
      "runtime": "student",
      "process": "console",
      "replicas": 1,
      "max_concurrent_processes": 1,
      "connections_per_process": 0,
      "connection_cap": 0,
      "php_memory_mb": 256,
      "status": "hypothesis_unmeasured"
    }
```
(`total_budgeted_connections = 121` и `unallocated_connections = 29` не меняются, т.к. `connection_cap = 0`.)

2. В `deadlines_ms` (`L539-549`) добавить явные ключи `idle_in_transaction`:
```json
  "deadlines_ms": {
    "runtime_statement": 5000,
    "runtime_lock": 1000,
    "runtime_idle_in_transaction": 10000,
    "short_transaction": 2000,
    "protected_command": 8000,
    "http_connect": 500,
    "http_total": 2000,
    "heavy_report_statement": 30000,
    "maintenance_lock": 2000,
    "maintenance_statement": 60000,
    "maintenance_idle_in_transaction": 30000
  }
```

### 4.2. Role-level `ALTER ROLE ... SET ...` в `tools/bin/db provision()` (`L1136-1163`)

В `provision()` прочитать `deadlines_ms` из `architecture/manifests/resource-budgets.json` (провалидировать, что все 6 целых значений `> 0`) и применить **раздельно** для `runtime` vs `migrator`/`maintenance`:

```php
$budgets = readJson(root().'/architecture/manifests/resource-budgets.json');
$deadlines = $budgets['deadlines_ms'] ?? [];
$reqMs = static function (string $key) use ($deadlines): int {
    $v = (int) ($deadlines[$key] ?? 0);
    if ($v < 1) {
        fail("db: deadlines_ms.{$key} is missing or non-positive");
    }

    return $v;
};

$runtimeTimeouts = [
    'statement_timeout' => $reqMs('runtime_statement'),               // 5000ms
    'lock_timeout' => $reqMs('runtime_lock'),                         // 1000ms
    'idle_in_transaction_session_timeout' => $reqMs('runtime_idle_in_transaction'), // 10000ms
];
$maintenanceTimeouts = [
    'statement_timeout' => $reqMs('maintenance_statement'),           // 60000ms
    'lock_timeout' => $reqMs('maintenance_lock'),                     // 2000ms
    'idle_in_transaction_session_timeout' => $reqMs('maintenance_idle_in_transaction'), // 30000ms
];
```

Внутри цикла `foreach ($plan['roles'] as $r)` (для `$r['login'] === true`, после `SET search_path`):
```php
$timeouts = $r['kind'] === 'runtime' ? $runtimeTimeouts : $maintenanceTimeouts;
foreach ($timeouts as $guc => $ms) {
    $db->exec("ALTER ROLE {$role} SET {$guc} = '{$ms}ms'");
}
```

Сводная таблица применяемых SQL-настроек ролей:

| Класс роли | Роли | `statement_timeout` | `lock_timeout` | `idle_in_transaction_session_timeout` |
|---|---|---|---|---|
| `runtime` | 12 × `<s>_runtime` | `5000ms` (`5s`) | `1000ms` (`1s`) | `10000ms` (`10s`) |
| `migrator` | 12 × `<s>_migrator` | `60000ms` (`1min`) | `2000ms` (`2s`) | `30000ms` (`30s`) |
| `maintenance` | 12 × `<s>_maintenance` | `60000ms` (`1min`) | `2000ms` (`2s`) | `30000ms` (`30s`) |

> **Важная особенность PostgreSQL 16 (учесть в runbook и тестах!):**
> 1. `ALTER ROLE ... SET ...` вступает в силу **только для новых LOGIN-сессий** (уже открытые соединения продолжают работать со старыми значениями до переподключения).
> 2. Внутри сессии `RESET ALL` (вызываемый `ConnectionHygiene::reset()`) сбрасывает сессионные изменения **именно к значениям `ALTER ROLE`** (например, `5s` / `1s` / `10s`), а **НЕ** к глобальному `0` сервера! В `tools/tests/db-connection-hygiene.php:44` проверить, что после `JobProcessing` `SHOW lock_timeout` возвращается ровно к `'1s'` (`1000ms`), `SHOW statement_timeout` — к `'5s'`, `SHOW idle_in_transaction_session_timeout` — к `'10s'`.
> 3. Heavy-report воркеры (если запускаются под `runtime`) могут точечно повышать `SET LOCAL statement_timeout = '30000ms'` строго в рамках одной read-only транзакции — по завершении транзакции значение автоматически вернётся к `5000ms`.

### 4.3. Проверка в `tools/bin/db matrix` и новом `tools/tests/db-role-timeouts.php`
1. В `matrix()` (`tools/bin/db`): проверить `pg_db_role_setting` / `pg_roles.rolconfig` для каждого LOGIN-роли на соответствие `resource-budgets.json`.
2. В `tools/tests/db-role-timeouts.php`:
   - Подключиться **новой** PDO-сессией под `school_runtime` и проверить `SHOW statement_timeout` (`5s`), `SHOW lock_timeout` (`1s`), `SHOW idle_in_transaction_session_timeout` (`10s`).
   - Подключиться **новой** PDO-сессией под `school_migrator` и `school_maintenance` и проверить `60s` (`1min`), `2s`, `30s`.
   - Выполнить live-проверку: под `school_runtime` сделать `SET LOCAL statement_timeout = '100ms'; SELECT pg_sleep(0.5);` → SQLSTATE `57014` (`query_canceled`); и проверить реальное срабатывание `lock_timeout = 1s` на удерживаемом lock → SQLSTATE `55P03` (`lock_not_available`).
   - Проверить, что `student` присутствует в `resource-budgets.json` с `connection_cap = 0` и `php_memory_mb = 128` (`http`).

---

## 5. Чеклист ловушек ревьюера

- [ ] `installCanonicalReference()` (K1) выполняется в единой SQL-транзакции (`beginTransaction` → `commit`, rollback при ошибке).
- [ ] Все **19** `SECURITY DEFINER` функций из `sql-functions.json` (K1, K2, `reconcilerecipients` + 16 миграционных) имеют `SET search_path = pg_catalog, pg_temp`; 15(+1) `integration.*` функций имеют `SET search_path = pg_catalog, integration, pg_temp`.
- [ ] Исторические миграции **не редактировались** — применены 5 новых upgrade-миграций с уникальными basename (`2026_11_30_000100_harden_ai_function_search_paths.php`, `2026_11_30_000100_harden_government_function_search_paths.php`, `2026_11_30_000101_harden_school_org_function_search_paths.php`, `2026_11_30_000102_harden_contingent_function_search_paths.php`, `2026_11_30_000103_harden_journal_function_search_paths.php`).
- [ ] Ассерты `search_path` обновлены во всех 5 местах (`tools/bin/db:1699,1719,1759`, `k1-canonical-reference.php:104`, `k2-binding.php:125`) с использованием `array_to_json(p.proconfig)` вместо хрупкого `proconfig::text`.
- [ ] `tools/bin/db verify` проверяет 100% `pg_proc` записей с `prosecdef = true` (правило `V7`), а негативный контроль в `db-function-security.php` доказывает, что gate реально ловит нарушение.
- [ ] В `provision()` `runtime` и `migrator`/`maintenance` получают **разные** таймауты из `resource-budgets.json` (`5s/1s/10s` vs `60s/2s/30s`).
- [ ] `student` BFF добавлен в `resource-budgets.json` с `connection_cap = 0` без увеличения `total_budgeted_connections`.
- [ ] `tools/tests/db-connection-hygiene.php` проверяет восстановление к role-default таймаутам (`1s`/`5s`/`10s`) после `RESET ALL`.
