---
id: T09
slug: database-process-and-timeout-budgets
wave: 3
kind: source
depends_on: [T08]
specs: [S00, S07]
audits: [DB, OPS, NEW]
evidence: plan/core-ench/evidence/T09.json
log_dir: storage/hybrid/modernization/T09
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T09: Добавить `student` в `resource-budgets.json` и применить role-level timeouts PostgreSQL в `db provision`

## 1. Цель и наблюдаемый дефект

На базовом коммите `6503d7ba675645364dd5475f927e4c42a0a94125` выявлены три взаимосвязанных пробела в управлении бюджетами процессов и таймаутами PostgreSQL 16:

1. **Отсутствует BFF `student` в `architecture/manifests/resource-budgets.json:1-598`:** в `process_allocations` описан `admin` BFF (`L491-510`, `connection_cap: 0`), но полностью отсутствует `student` BFF (`http` и `console`), из-за чего генераторы и проверки бюджетов не имеют единого источника правды для `student-http` (что является обязательным предусловием для `T34`).
2. **Неполные дедлайны и отсутствие role-level таймаутов PostgreSQL:** в `architecture/manifests/resource-budgets.json:539-549` (`deadlines_ms`) отсутствуют ключи `runtime_idle_in_transaction` и `maintenance_idle_in_transaction`, а функция `provision()` в `tools/bin/db:1136-1163` выставляет для LOGIN-ролей только `search_path`, но **не применяет** `ALTER ROLE ... SET statement_timeout / lock_timeout / idle_in_transaction_session_timeout`. В результате зависшие запросы, блокировки и «подвисшие» транзакции в `runtime`-ролях не ограничены на уровне роли PostgreSQL.
3. **Нет проверки восстановления role-default таймаутов после `RESET ALL`:** `tools/tests/db-connection-hygiene.php:1-55` (в частности `L44`) проверяет `ConnectionHygiene::reset()`, но не фиксирует, что в PostgreSQL 16 `RESET ALL` возвращает сессионные параметры именно к значениям `ALTER ROLE` (`5s` / `1s` / `10s`), а не к глобальному `0` сервера.

**Цель задачи:** закрепить `student` BFF и `idle_in_transaction` бюджеты в `architecture/manifests/resource-budgets.json`, применить раздельные role-level таймауты (`runtime` vs `migrator`/`maintenance`) в `tools/bin/db provision()`, добавить их проверку в `tools/bin/db matrix()`, обновить `tools/tests/db-connection-hygiene.php` и создать live-тест `tools/tests/db-role-timeouts.php`.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьер `T08` завершён (`plan/core-ench/evidence/T08.json` имеет `status: "done"`), изменения `T02` в `tools/bin/db` (K1 в транзакции, `pg_temp`, правило `V7`) уже присутствуют в рабочем дереве.

### Обязательное чтение перед правками
- `plan/core-ench/decisions.md`: `D08` (PostgreSQL 16 role timeouts и бюджет `student` BFF).
- `plan/core-ench/specs/S00-execution-contract.md`: §1–§3, §5 (контракт `write_scope`, формат `plan/core-ench/evidence/T09.json`, `canonical_metadata_deltas`).
- `plan/core-ench/specs/S07-postgres-security-and-budgets.md`: §4.1–§4.3 (бюджет `student`, таблица role-level таймаутов, `RESET ALL`, `matrix()`, `db-role-timeouts.php`) и §5 (чеклист ловушек ревьюера).
- Из `read_scope` и `modify`:
  - `packages/runtime/src/Database/ConnectionHygiene.php` (`L19-54`)
  - `tools/bin/db` (`L1120-1210` — `provision()`, а также реализация `matrix()`)
  - `architecture/manifests/resource-budgets.json` (`L485-560`)
  - `tools/tests/db-connection-hygiene.php` (`L1-55`)

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T09`):

### Разрешено изменять (`modify`)
- `tools/bin/db`
- `architecture/manifests/resource-budgets.json`
- `tools/tests/db-connection-hygiene.php`

### Разрешено создавать (`create`)
- `tools/tests/db-role-timeouts.php`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T09.json`

### Область чтения (`read_scope`)
- `packages/runtime/src/Database/ConnectionHygiene.php`

### Не трогать / Out-of-Scope
- Любые файлы из `plan/core-ench/inventory/generated-files.json` (запрещено запускать `php tools/bin/workspace manifest --write` или `php tools/bin/compose-prod --write` в этой задаче — это выполняется в барьере `T17`).
- `packages/runtime/src/Database/ConnectionHygiene.php` (только чтение; доработки `ConnectionHygiene` относятся к `T20`).
- `tools/bin/compose-prod`, `docker/php/php.ini`, `apps/student/config/student.php` (относятся к `T13`/`T34`/`T05`).
- Существующий код `SECURITY DEFINER` / `V7` / K1 / K2 в `tools/bin/db` из `T02` — сохранять без регрессий.
- Не редактировать `plan/core-ench/execution.json`, `plan/core-ench/write-scopes.json`, `plan/core-ench/decisions.md` и несвязанные изменения в рабочем дереве.

## 4. Пошаговая инструкция реализации

### Шаг 1. Обновить `architecture/manifests/resource-budgets.json`
1. В массиве `process_allocations` (сразу после записей `admin` на `L491-510`) добавить две записи для `student` BFF точно по `S07` §4.1:
   - `runtime: "student"`, `process: "http"`, `replicas: 1`, `max_concurrent_processes: 2`, `connections_per_process: 0`, `connection_cap: 0`, `php_memory_mb: 128`, `status: "hypothesis_unmeasured"`.
   - `runtime: "student"`, `process: "console"`, `replicas: 1`, `max_concurrent_processes: 1`, `connections_per_process: 0`, `connection_cap: 0`, `php_memory_mb: 256`, `status: "hypothesis_unmeasured"`.
2. Убедиться, что агрегаты подключений (`total_budgeted_connections = 121`, `unallocated_connections = 29`) не изменились, так как у `student` `connection_cap = 0`.
3. В секции `deadlines_ms` (`L539-549`) добавить два недостающих ключа и сохранить все существующие значения:
   - `"runtime_statement": 5000`
   - `"runtime_lock": 1000`
   - `"runtime_idle_in_transaction": 10000`
   - `"short_transaction": 2000`
   - `"protected_command": 8000`
   - `"http_connect": 500`
   - `"http_total": 2000`
   - `"heavy_report_statement": 30000`
   - `"maintenance_lock": 2000`
   - `"maintenance_statement": 60000`
   - `"maintenance_idle_in_transaction": 30000`

### Шаг 2. Применить role-level таймауты в `tools/bin/db` (`provision()` и `matrix()`)
1. Вынести хелпер чтения и fail-closed валидации таймаутов из `architecture/manifests/resource-budgets.json` (`deadlines_ms`):
   - Проверять, что все 6 ключей (`runtime_statement`, `runtime_lock`, `runtime_idle_in_transaction`, `maintenance_statement`, `maintenance_lock`, `maintenance_idle_in_transaction`) присутствуют и являются положительными целыми (`>= 1`); при отсутствии или неположительном значении вызывать `fail(...)`.
   - Сформировать два словаря:
     - для `kind === 'runtime'`: `statement_timeout => 5000`, `lock_timeout => 1000`, `idle_in_transaction_session_timeout => 10000`;
     - для `kind === 'migrator'` и `kind === 'maintenance'`: `statement_timeout => 60000`, `lock_timeout => 2000`, `idle_in_transaction_session_timeout => 30000`.
2. В `provision()` (`tools/bin/db:1136-1163`) внутри цикла `foreach ($plan['roles'] as $r)` для всех ролей с `$r['login'] === true` (после `ALTER ROLE ... SET search_path = ...`) выполнить:
   ```php
   $timeouts = $r['kind'] === 'runtime' ? $runtimeTimeouts : $maintenanceTimeouts;
   foreach ($timeouts as $guc => $ms) {
       $db->exec("ALTER ROLE {$role} SET {$guc} = '{$ms}ms'");
   }
   ```
   Не применять эти GUC к NOLOGIN-ролям (`*_owner`, `identity_k1`, `files_k2`) и не менять `search_path`.
3. В `matrix()` (`tools/bin/db`) добавить проверку `pg_roles.rolconfig` (через `array_to_json(rolconfig)::text` и `json_decode`) для каждой из 36 LOGIN-ролей (`12 × runtime`, `12 × migrator`, `12 × maintenance`):
   - Извлечь пары `statement_timeout`, `lock_timeout`, `idle_in_transaction_session_timeout` из `rolconfig` и сверить с ожидаемыми значениями из `resource-budgets.json` (учитывая каноническую нормализацию PostgreSQL: `'5000ms'` или `'5s'`, `'60000ms'` или `'1min'`, `'1000ms'` или `'1s'`, `'2000ms'` или `'2s'`, `'10000ms'` или `'10s'`, `'30000ms'` или `'30s'` — парсить к миллисекундам для точного сравнения без хрупкости).
   - При расхождении хотя бы у одной LOGIN-роли `tools/bin/db matrix` обязан фиксировать провал (`exit 1`).

### Шаг 3. Обновить `tools/tests/db-connection-hygiene.php`
1. Проверить текущие проверки в `tools/tests/db-connection-hygiene.php:1-55`.
2. Обновить/дополнить проверку после `JobProcessing` / `ConnectionHygiene::reset()` (`L44`):
   - Перед сбросом временно выставить на сессии `SET lock_timeout = '250ms'`, `SET statement_timeout = '900ms'`, `SET idle_in_transaction_session_timeout = '2500ms'`.
   - После вызова `ConnectionHygiene::reset()` (`RESET ALL`) убедиться, что для runtime-роли значения вернулись ровно к role-default из `ALTER ROLE` (`SHOW lock_timeout` = `'1s'`, `SHOW statement_timeout` = `'5s'`, `SHOW idle_in_transaction_session_timeout` = `'10s'`), а не к `'0'`.
   - Если тест запускается на свежей сессии под `school_runtime` (или иной LOGIN-ролью), убедиться, что перед подключением выполнен `provision` или роли уже имеют выставленные таймауты.

### Шаг 4. Создать `tools/tests/db-role-timeouts.php`
Реализовать автономный PHP CLI-тест со следующими обязательными проверками:
1. **Проверка манифеста `resource-budgets.json`:**
   - `student` присутствует в `process_allocations` для процессов `http` (`connection_cap === 0`, `php_memory_mb === 128`, `max_concurrent_processes === 2`) и `console` (`connection_cap === 0`, `php_memory_mb === 256`).
   - Все 6 ключей `deadlines_ms` (`runtime_statement`, `runtime_lock`, `runtime_idle_in_transaction`, `maintenance_statement`, `maintenance_lock`, `maintenance_idle_in_transaction`) присутствуют и положительны; `total_budgeted_connections` не вырос.
2. **Проверка новых LOGIN-сессий PostgreSQL (live PG):**
   - После `provision` открыть **новые** PDO-соединения под `school_runtime`, `school_migrator` и `school_maintenance`.
   - Для `school_runtime` проверить `SHOW statement_timeout` === `'5s'`, `SHOW lock_timeout` === `'1s'`, `SHOW idle_in_transaction_session_timeout` === `'10s'`.
   - Для `school_migrator` и `school_maintenance` проверить `SHOW statement_timeout` === `'1min'` (60000ms), `SHOW lock_timeout` === `'2s'`, `SHOW idle_in_transaction_session_timeout` === `'30s'`.
   - Проверить через `pg_roles` (`rolconfig`), что все 36 LOGIN-ролей кластера имеют корректные настройки.
3. **Live enforcement checks под `school_runtime`:**
   - `statement_timeout`: внутри транзакции выполнить `SET LOCAL statement_timeout = '100ms'; SELECT pg_sleep(0.5);` → поймать `PDOException` с SQLSTATE `57014` (`query_canceled`), после `ROLLBACK` убедиться, что `SHOW statement_timeout` снова `'5s'`.
   - `lock_timeout`: из соединения 1 (`school_runtime`) открыть транзакцию и взять `SELECT pg_advisory_xact_lock(9910901)`; из соединения 2 (`school_runtime`) выполнить `SELECT pg_advisory_xact_lock(9910901)` → поймать `PDOException` с SQLSTATE `55P03` (`lock_not_available`) в пределах ~`1.0–2.5s` (подтверждает срабатывание role-level `lock_timeout = 1s` без ручного `SET`).

### Шаг 5. Зафиксировать `canonical_metadata_deltas` и квитанцию `plan/core-ench/evidence/T09.json`
В `plan/core-ench/evidence/T09.json` добавить запись в `canonical_metadata_deltas` для барьера `T17`:
- `target_barrier: "T17"`, `kind: "resource_budgets_updated"`, `reason: "Added student BFF allocations and idle_in_transaction deadlines to architecture/manifests/resource-budgets.json"`, `commands: ["php tools/bin/workspace check"]`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без регрессий:**
  - `bash tools/tests/db-clean-install.sh` (полная чистая установка схем, ролей, миграций, `db catalog`, `db verify`, `db matrix`).
  - Проверки `SECURITY DEFINER` и `V7` из `T02` (не ослабляются).
  - Существующие проверки сброса сессионных переменных (`application_name`, `edufy.tenant_id`, `edufy.tenant_type`) в `tools/tests/db-connection-hygiene.php`.
- **Намеренно обновляется:**
  - `tools/tests/db-connection-hygiene.php`: ожидание после `RESET ALL` синхронизировано с role-level таймаутами `school_runtime` (`lock_timeout = '1s'`, `statement_timeout = '5s'`, `idle_in_transaction_session_timeout = '10s'`), вместо нулевых значений по умолчанию сервера.

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T09` и выполнить все обязательные проверки с сохранением логов строго в `storage/hybrid/modernization/T09/`:

```bash
mkdir -p storage/hybrid/modernization/T09

php tools/tests/db-role-timeouts.php \
  2>&1 | tee storage/hybrid/modernization/T09/db-role-timeouts.log

php tools/tests/db-connection-hygiene.php \
  2>&1 | tee storage/hybrid/modernization/T09/db-connection-hygiene.log

bash tools/tests/db-clean-install.sh \
  2>&1 | tee storage/hybrid/modernization/T09/db-clean-install.log

php tools/bin/plan-check --verify-diff T09 \
  2>&1 | tee storage/hybrid/modernization/T09/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T09 \
  2>&1 | tee storage/hybrid/modernization/T09/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все 5 команд завершаются с `exit_code = 0`.
- `db-role-timeouts.log`: подтверждены `student` в `resource-budgets.json`, все 36 LOGIN-ролей в `pg_roles`, live-срабатывание SQLSTATE `57014` (`statement_timeout`) и SQLSTATE `55P03` (`lock_timeout`).
- `db-connection-hygiene.log`: подтверждено восстановление к `1s` / `5s` / `10s` после `RESET ALL`.
- `db-clean-install.log`: полный чистый прогон `provision` + `migrate` + `verify` + `matrix` зелёный.
- `plan-check --verify-diff T09` и `--verify-evidence T09`: `0` нарушений `write_scope` и валидная квитанция.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `ALTER ROLE ... SET ...` в PostgreSQL 16 применяется только к **новым** LOGIN-сессиям и не обрывает уже открытые соединения.
  - `migrator` и `maintenance` получают увеличенные лимиты (`60s` statement / `2s` lock / `30s` idle-in-tx), чтобы миграции и обслуживание партиций не ловили ложные таймауты runtime-профиля.
  - Для редких тяжёлых read-only отчётов под `runtime` остаётся штатный механизм `SET LOCAL statement_timeout = '30000ms'` внутри одной транзакции (по её завершении таймаут автоматически возвращается к `5s`).
  - Добавление `student` с `connection_cap = 0` не меняет суммарный бюджет подключений PostgreSQL (`121`).
- **Безопасный откат:**
  - Для снятия role-level таймаутов достаточно выполнить `ALTER ROLE <role> RESET statement_timeout; ALTER ROLE <role> RESET lock_timeout; ALTER ROLE <role> RESET idle_in_transaction_session_timeout;` и откатить правки в `tools/bin/db` и `architecture/manifests/resource-budgets.json`.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T09.json`:

- [ ] `student` добавлен в `architecture/manifests/resource-budgets.json` для `http` (`connection_cap: 0`, `php_memory_mb: 128`, `max_concurrent_processes: 2`) и `console` (`connection_cap: 0`, `php_memory_mb: 256`), при этом `total_budgeted_connections` остался `121`.
- [ ] В `tools/bin/db provision()` роли `runtime` (`5000ms`/`1000ms`/`10000ms`) и `migrator`/`maintenance` (`60000ms`/`2000ms`/`30000ms`) получают **разные** таймауты из `architecture/manifests/resource-budgets.json` (без хардкода магических чисел в SQL).
- [ ] `ALTER ROLE ... SET` применяется только к LOGIN-ролям (36 ролей) и не затрагивает `*_owner` / `identity_k1` / `files_k2`.
- [ ] `tools/bin/db matrix` проверяет реальные значения `rolconfig` в PostgreSQL против `resource-budgets.json` с корректной нормализацией единиц времени PG (`5s`, `1min`, `10s`).
- [ ] `tools/tests/db-role-timeouts.php` открывает **новые** PDO-сессии и доказывает реальное срабатывание SQLSTATE `57014` и SQLSTATE `55P03` под `school_runtime`.
- [ ] `tools/tests/db-connection-hygiene.php` подтверждает, что `ConnectionHygiene::reset()` (`RESET ALL`) восстанавливает таймауты именно к role-default (`1s`/`5s`/`10s`), а не к `0`.
- [ ] В рабочем дереве не изменён ни один файл из `plan/core-ench/inventory/generated-files.json`, `plan-check --verify-diff T09` возвращает `exit 0`.
