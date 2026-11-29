---
id: T25
slug: integrate-protocols-and-runtime-primitives
wave: 6
kind: barrier
depends_on: [T18, T19, T20, T21, T22, T23, T24]
specs: [S00]
audits: [OUT, WIRE, DB, OPS, FILES, CTX]
evidence: plan/core-ench/evidence/T25.json
log_dir: storage/hybrid/modernization/T25
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T25: Интеграционный барьер Wave 5: обновление `GEN`, Compose и проверка совместимости JCS/Outbox/`ctx`

## 1. Цель и наблюдаемый дефект

В Wave 5 семь параллельных `source`-задач (`T18`, `T19`, `T20`, `T21`, `T22`, `T23`, `T24`) внесли изолированные изменения в исходники без права модифицировать общие генерируемые файлы из `plan/core-ench/inventory/generated-files.json`:

- `T18` обновила схему `integration.deliveries` и функции `integration.*` в `tools/bin/db`.
- `T19` переключила `WireKernel` и 4 владельцев (`AiCore`, `Moderation`, `Government`, `Platform`) на RFC 8785 JCS v1 writer + legacy 64-hex dual-read.
- `T20` добавила `TenantSqlTransaction` и `TenantSqlPolicyRegistry` в `packages/runtime`.
- `T21` обновила генератор `tools/bin/compose-prod` (dir-mount секретов `/run/secrets/<service>:ro`, Student `SESSION_DRIVER=redis`, Redis 7 AOF + `noeviction`), `FileSecrets` и `StudentServiceProvider`, оставив tracked `compose.prod.yaml` и `compose.prod.files.yaml` до барьера.
- `T22` добавила миграцию `ai_partition_maintenance_steps` и перепривязала `PartitionRetentionPort` на `LocalAiPartitionRetention` в `AiCore`.
- `T23` добавила `ReadableFileBytes`, `AuthorizedDownload`, `docker/nginx/files-internal.conf` и потоковую выдачу в `Files`.
- `T24` добавила `tools/bin/ctx`, `context-pack --compact` и перевела `tools/bin/capabilities` на `ast-facts`.

**Наблюдаемый дефект до барьера `T25`:**
1. Tracked файлы `compose.prod.yaml` и `compose.prod.files.yaml` (входящие в `plan/core-ench/inventory/generated-files.json`) не отражают изменения `T21` из `tools/bin/compose-prod`.
2. Манифесты, карточки модулей `architecture/generated/modules/` и `architecture/generated/ast-facts/` не отражают новые миграции/классы/DI-привязки из `T20`, `T22`, `T23`.
3. Сквозная совместимость всех 7 веток Wave 5 (`workspace check`, `contracts check`, `compose-prod-hardening.sh`, JCS, Outbox, `ctx`) ещё не подтверждена единым интеграционным прогоном перед стартом Wave 7 (`T26..T32`).

**Цель задачи:** выполнить все накопленные `canonical_metadata_deltas` от `T18..T24`, перегенерировать исключительно разрешённый `GEN`-набор из `plan/core-ench/inventory/generated-files.json` (плюс свежие `ast-facts`), прогнать сквозные гейты и affected scoped suites, и открыть переход к Wave 7.

## 2. Предусловия и обязательное чтение

### Предусловия (fail-closed — проверять в самом начале!)
Все 7 квитанций Wave 5 обязаны существовать, иметь `"status": "done"`, `0` невыполненных/пропущенных проверок и проходить `php tools/bin/plan-check --verify-evidence <ID>`:
- `plan/core-ench/evidence/T18.json`
- `plan/core-ench/evidence/T19.json`
- `plan/core-ench/evidence/T20.json`
- `plan/core-ench/evidence/T21.json`
- `plan/core-ench/evidence/T22.json`
- `plan/core-ench/evidence/T23.json`
- `plan/core-ench/evidence/T24.json`

Если хотя бы одна квитанция отсутствует или имеет статус не `"done"`, барьер `T25` **немедленно останавливается** и записывает `"status": "blocked"` в `plan/core-ench/evidence/T25.json`.

### Обязательное чтение
1. `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §4 (правила барьерных задач), §5 (антипаттерны).
2. `plan/core-ench/inventory/generated-files.json` — точный закрытый перечень из 108 разрешённых `GEN`-файлов.
3. Все 7 файлов квитанций `plan/core-ench/evidence/T18.json` .. `plan/core-ench/evidence/T24.json` (особенно секции `canonical_metadata_deltas`!).

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`)
- `[]` (прямые не-`GEN` исходники запрещены!)
- Разрешён **`GEN`-набор** (`uses_gen_set: true`): исключительно 108 файлов, явно перечисленных в `plan/core-ench/inventory/generated-files.json` (в частности `compose.prod.yaml`, `compose.prod.files.yaml`, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, `architecture/generated/dependencies.json`, карточки `architecture/generated/modules/AiCore.json`, `architecture/generated/modules/Files.json` и остальных 19 модулей, каталоги `bootstrap/catalog/`, `CONTEXT.md` и `contracts/` OpenAPI/AsyncAPI артефакты из этого списка).

### Разрешено создавать (`create`)
- `[]`

### Файл квитанции доказательств (`evidence`)
- `plan/core-ench/evidence/T25.json`

### Только для чтения (`read_scope`)
- `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- **СТРОГО ЗАПРЕЩЕНО (S00 §4 п.4):** «тихо чинить» бизнес-код, тесты, миграции, скрипты в `tools/`, `packages/`, `modules/`, `apps/` или `docker/` внутри барьерной задачи `T25`! При обнаружении дефекта в любой из задач `T18..T24` барьер фиксирует `"status": "blocked"` в `plan/core-ench/evidence/T25.json` с точным указанием задачи-владельца и причины, и останавливается.
- **НЕ изменять** файлы `composer.lock` приложений в `apps/` (ни одна задача Wave 5 не меняла `composer.json`).
- **НЕ изменять** `architecture/manifests/data-ownership.json` (он не входит в `plan/core-ench/inventory/generated-files.json`; если `workspace check` обнаружит незадекларированную таблицу вроде `ai_partition_maintenance_steps` в `data-ownership.json`, зафиксировать `status: "blocked"` с указанием необходимости добавить её в `data-ownership.json` через владеющую задачу или явный план-дельта).

## 4. Пошаговая инструкция реализации

### Шаг 1. Верифицировать готовность всех 7 задач Wave 5 и собрать `canonical_metadata_deltas`
1. Прогнать валидатор квитанций для каждой предшествующей задачи:
   ```bash
   for tid in T18 T19 T20 T21 T22 T23 T24; do
       php tools/bin/plan-check --verify-evidence "$tid"
   done
   ```
2. Убедиться, что в каждом `plan/core-ench/evidence/T{18..24}.json` поле `"status"` равно `"done"`.
3. Свести все объекты `canonical_metadata_deltas` с `"target_barrier": "T25"` из `T18..T24`:
   - От `T18` (`db_integration_schema_verification`): перепроверка `delivery-fence.sh` и `delivery-retry-policy.php` в интегрированном дереве.
   - От `T19` (`wire_jcs_compatibility_verification`): перепроверка `wire-fingerprint-compatibility.php` и owner wire-тестов.
   - От `T20` (`runtime_tenancy_primitive_verification`): перепроверка `db-connection-hygiene.php` и `TenantSqlTransactionTest.php`.
   - От `T21` (`compose_prod_regenerate`): обязательная перегенерация `compose.prod.yaml` и `compose.prod.files.yaml` через `php tools/bin/compose-prod --write` и `php tools/bin/compose-prod --write --files`.
   - От `T22` (`workspace_manifest_and_ast_facts`): обновление `workspace manifest --write` и пересборка `ast-facts` для `ai` (новая привязка `LocalAiPartitionRetention` + новая миграция `ai_partition_maintenance_steps`).
   - От `T23` (`workspace_manifest_and_ast_facts`): обновление `workspace manifest --write` и пересборка `ast-facts` для `files` (новая привязка `ReadableFileBytes` + `AuthorizedDownload`).
   - От `T24` (`ctx_smoke_verification`): проверка `php tools/bin/ctx locate jrn_marks`, `php tools/bin/ctx slice ai.runs.decide --json`, `php tools/tests/ctx.php` поверх обновлённых манифестов и `ast-facts`.

### Шаг 2. Выполнить все генераторы `GEN`-артефактов в строгом порядке
1. Перегенерировать манифесты и карточки модулей:
   ```bash
   php tools/bin/workspace manifest --write
   ```
2. Перегенерировать оба production Compose-файла (применяет `T21` dir-mount секретов, `student` `SESSION_DRIVER=redis`, Redis 7 AOF + `noeviction`):
   ```bash
   php tools/bin/compose-prod --write
   php tools/bin/compose-prod --write --files
   ```
3. Если в `plan/core-ench/inventory/generated-files.json` (или после `T14`/`T17`) обновлены пути `ast-facts`, освежить `ast-facts` для затронутых сервисов Wave 5 (`ai`, `files`, `government`, `moderation`, `platform`, `school`, `student`):
   - **Важно:** предварительно проверить, что обновляемые пути `ast-facts` разрешены `plan-check --verify-diff T25` (либо лежат в `GEN`-наборе / gitignored `storage/`); если какой-то файл `ast-facts` не входит в `plan/core-ench/inventory/generated-files.json`, не оставлять несанкционированный diff за пределами `write_scope` `T25`!
4. Выполнить архитектурные проверки согласованности:
   ```bash
   php tools/bin/workspace check
   php tools/bin/contracts check
   ```

### Шаг 3. Выполнить кросс-проверку совместимости всех 7 подсистем Wave 5
1. **Outbox (`T18`):** `bash tools/tests/delivery-fence.sh` и `php tools/tests/delivery-retry-policy.php`.
2. **Wire JCS (`T19`):** `php tools/tests/wire-fingerprint-compatibility.php`.
3. **Tenancy SQL (`T20`):** `php tools/tests/db-connection-hygiene.php school`.
4. **Production Secrets & Redis Sessions (`T21` на уже регенерированных `compose.prod.yaml` и `compose.prod.files.yaml`!):**
   - `bash tools/tests/compose-prod-hardening.sh`
   - `bash tools/tests/production-secrets.sh`
   - `bash tools/tests/compose-session-cookie.sh`
   - `php tools/bin/test service student --suite component`
5. **AI Partitions (`T22`):** `tools/bin/suite ai AiCore integration --filter=AiPartitionMaintenanceTest`.
6. **Files Streaming (`T23`):** `tools/bin/suite files Files integration --filter='DownloadStreamingTest|UploadProtocolTest'`.
7. **Context CLI & Capabilities (`T24`):**
   - `php tools/bin/ctx locate jrn_marks`
   - `php tools/bin/ctx slice ai.runs.decide --json`
   - `php tools/tests/ctx.php`
   - `php tools/tests/workspace-context.php`

### Шаг 4. Проверить строгий diff барьера и оформить `plan/core-ench/evidence/T25.json`
1. Прогнать `php tools/bin/plan-check --verify-diff T25`: убедиться, что 100% изменённых файлов принадлежат исключительно `plan/core-ench/inventory/generated-files.json` + `plan/core-ench/evidence/T25.json`.
2. Оформить `plan/core-ench/evidence/T25.json` с `canonical_metadata_deltas: []` (все дельты Wave 5 поглощены этим барьером!), полным списком `checks` с `exit_code === 0` и заполненным `reviewer_traps_verified`.
3. Прогнать `php tools/bin/plan-check --verify-evidence T25` и `php tools/bin/plan-check --all`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:**
  - В барьерной задаче `T25` **ни один тест не изменяется**.
  - Все существующие и новые тесты из Wave 1, Wave 3 и Wave 5 (`T18..T24`) обязаны оставаться зелёными на регенерированных `GEN`-файлах.

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T25

# 1. Регенерация GEN и базовые архитектурные гейты (обязательные команды из execution.json)
php tools/bin/workspace manifest --write \
  2>&1 | tee storage/hybrid/modernization/T25/workspace-manifest.log
php tools/bin/compose-prod --write \
  2>&1 | tee storage/hybrid/modernization/T25/compose-prod.log
php tools/bin/compose-prod --write --files \
  2>&1 | tee storage/hybrid/modernization/T25/compose-prod-files.log
php tools/bin/workspace check \
  2>&1 | tee storage/hybrid/modernization/T25/workspace-check.log
php tools/bin/contracts check \
  2>&1 | tee storage/hybrid/modernization/T25/contracts-check.log

# 2. Интеграционная проверка Wave 5 (JCS, Outbox, Tenancy, Prod Compose, AI Partitions, Files Streaming, ctx)
php tools/bin/ctx locate jrn_marks \
  2>&1 | tee storage/hybrid/modernization/T25/ctx-locate-jrn-marks.log
php tools/tests/ctx.php \
  2>&1 | tee storage/hybrid/modernization/T25/ctx.log
php tools/tests/wire-fingerprint-compatibility.php \
  2>&1 | tee storage/hybrid/modernization/T25/wire-fingerprint-compatibility.log
bash tools/tests/delivery-fence.sh \
  2>&1 | tee storage/hybrid/modernization/T25/delivery-fence.log
php tools/tests/delivery-retry-policy.php \
  2>&1 | tee storage/hybrid/modernization/T25/delivery-retry-policy.log
bash tools/tests/compose-prod-hardening.sh \
  2>&1 | tee storage/hybrid/modernization/T25/compose-prod-hardening.log
bash tools/tests/production-secrets.sh \
  2>&1 | tee storage/hybrid/modernization/T25/production-secrets.log
bash tools/tests/compose-session-cookie.sh \
  2>&1 | tee storage/hybrid/modernization/T25/compose-session-cookie.log
php tools/bin/test service student --suite component \
  2>&1 | tee storage/hybrid/modernization/T25/student-component.log
tools/bin/suite ai AiCore integration --filter=AiPartitionMaintenanceTest \
  2>&1 | tee storage/hybrid/modernization/T25/ai-partition-maintenance.log
tools/bin/suite files Files integration --filter='DownloadStreamingTest|UploadProtocolTest' \
  2>&1 | tee storage/hybrid/modernization/T25/files-streaming.log

# 3. Валидация diff, evidence и всего DAG
php tools/bin/plan-check --verify-diff T25 \
  2>&1 | tee storage/hybrid/modernization/T25/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T25 \
  2>&1 | tee storage/hybrid/modernization/T25/plan-check-evidence.log
php tools/bin/plan-check --all \
  2>&1 | tee storage/hybrid/modernization/T25/plan-check-all.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code === 0`.
- `compose.prod.yaml` и `compose.prod.files.yaml` актуальны и проходят `compose-prod-hardening.sh` и `production-secrets.sh` без дрейфа.
- `php tools/bin/ctx locate jrn_marks` возвращает `service=school`, `module=Journal`.
- `php tools/bin/plan-check --verify-diff T25` подтверждает 0 правок за пределами `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T25.json`.

## 7. Совместимость и безопасный откат

- **Совместимость:**
  - Все 7 изменений Wave 5 объединяются в согласованный снапшот манифестов и production Compose-файлов; Wave 7 (`T26..T32`) получает консистентную базу (`TenantSqlTransaction` для `T27`, `ReadableFileBytes` для `T29`, `ctx`/`ast-facts` для `T32`, обновлённую `integration.deliveries` для `T26`).
- **Безопасный откат:**
  - Откат самого барьера — `git revert` коммита `T25` (откатывает только генерируемые файлы `GEN` до состояния `T17`). При обнаружении дефекта в конкретной задаче Wave 5 откатывается/исправляется именно соответствующая source-задача, а затем `T25` перепрогоняется заново.

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T25.json` заполнить `reviewer_traps_verified`:

1. **Проверены все 7 квитанций Wave 5 (`T18..T24`):** каждая имеет `status === "done"` и прошла `plan-check --verify-evidence`.
2. **Все `canonical_metadata_deltas` от `T18..T24` закрыты:** выполнены `workspace manifest --write`, `compose-prod --write`, `compose-prod --write --files`, `workspace check`, `contracts check` и все целевые верификационные команды.
3. **Ноль «тихих фиксов» вне `GEN`:** `plan-check --verify-diff T25` подтверждает, что не изменено ни одного файла за пределами `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T25.json`.
4. **Реальные `compose.prod.yaml` и `compose.prod.files.yaml` прошли гейты:** `compose-prod-hardening.sh` и `production-secrets.sh` проверили именно обновлённые tracked Compose-файлы (dir-mount `/run/secrets/<service>:ro`, `student` `SESSION_DRIVER=redis`, Redis 7 AOF + `noeviction`, `nocopy`, `SIGQUIT`/`SIGTERM`).
5. **Сквозная совместимость JCS/Outbox/`ctx`:** `wire-fingerprint-compatibility.php`, `delivery-fence.sh`, `delivery-retry-policy.php`, `ctx locate jrn_marks` и `tools/tests/ctx.php` все зелёные в едином интегрированном состоянии.
6. **Отсутствие skipped/incomplete тестов:** в `plan/core-ench/evidence/T25.json` нет ни одной проверки со статусом `skipped` или `not-run`, все `exit_code === 0`.
