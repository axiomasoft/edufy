---
id: T33
slug: integrate-observability-security-and-dev
wave: 8
kind: barrier
depends_on: [T26, T27, T28, T29, T30, T31, T32]
specs: [S00]
audits: [OUT, DB, WIRE, FILES, BOUND, DEV, CTX]
evidence: plan/core-ench/evidence/T33.json
log_dir: storage/hybrid/modernization/T33
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T33: Интеграционный барьер Wave 7: обновление `GEN`, проверка `W10`, RLS `EXPLAIN` и readiness-каталогов

## 1. Цель и наблюдаемый дефект

### Наблюдаемый дефект (причина существования интеграционного барьера Wave 8)
В параллельной Wave 7 (`T26`..`T32`) семь независимых задач модифицировали исходный код, миграции, контракты, инструменты статических границ и dev-контур, соблюдая строгий запрет на запись в `GEN`-множество из `plan/core-ench/inventory/generated-files.json` (`108` сгенерированных файлов):
- `T26` добавил SQL-функцию `integration.consumer_diagnostics_v1()` и раздельные consumer-сигналы `/ready` (`packages/runtime`, `tools/bin/db`).
- `T27` добавил миграцию RLS `modules/school/SchoolOrg/database/migrations/2026_11_30_000800_enable_calendar_day_rls.php`, интеграцию `TenantSqlTransaction` и `EXPLAIN (ANALYZE, BUFFERS)` квитанцию.
- `T28` добавил `Edufy\Wire\Deadline`, `PersistentCurlTransport`, outbound W3C `traceparent`, `#[\NoDiscard]` и `WireDeadline` middleware (`packages/wire`, `packages/runtime`).
- `T29` добавил `Files/config/storage.php`, контракты `ConditionalFileWrite` / `ConditionalWriteResult` и консольную команду `files:verify-recovery`.
- `T30` добавил 4 горизонтальных конфига Deptrac (`modules-{school,commerce,content,community}.yaml`), `modules-baseline.yaml`, `noImplicitQueryBuilderCall: true` и усиление ShipMonk.
- `T31` очистил `compose.yaml`, удалил `writeComposeProfiles()` (новое правило `W10`), добавил rootless/Compose `>= 2.24.4` в `workspace-env` и сценарный контур `dev-contour`.
- `T32` реализовал per-operation сужение в `tools/bin/impact`.

Без единого интеграционного барьера `T33`:
1. `GEN`-файлы (`architecture/generated/modules/*.json`, `architecture/generated/dependencies.json`, `modules/*/*/CONTEXT.md`, `apps/*/bootstrap/catalog/*.json`, `architecture/manifests/{modules,profiles}.json`, `docs/architecture/reference/module-map.md`) могут отставать от новых контрактов/миграций/команд `T27` и `T29`.
2. Кэш `architecture/generated/ast-facts/*.json` (используемый в `T24` и `T32`) устареет (`stale`) после правок `T27` (`SchoolOrg`) и `T29` (`Files`) — пока он не обновлён, `tools/bin/impact` (`T32`) и `tools/bin/capabilities --enable` (`T24`) будут уходить в fallback/отказ.
3. Необходимо централизованно свести все `canonical_metadata_deltas` Wave 7, перепроверить `W10`, квитанции RLS `EXPLAIN`, готовность `/ready` и горизонтальный Deptrac перед стартом Wave 9 (`T34`..`T40`).

### Цель задачи
1. Проверить, что все 7 квитанций `plan/core-ench/evidence/T26.json`..`plan/core-ench/evidence/T32.json` валидны и имеют `status === "done"`.
2. Собрать и исполнить все накопленные `canonical_metadata_deltas` с `target_barrier === "T33"` и регенерировать `GEN`-файлы исключительно штатными генераторами (`workspace manifest --write`, `contracts export --check`, и обновление `ast-facts` для затронутых сервисов, если входит в контур валидации без нарушения `write_scope`).
3. Провести сводную кросс-проверку Wave 7: `workspace check` (вкл. `W10`), `contracts check`, горизонтальный Deptrac (`module-boundary-ratchet.php`), верификацию квитанции RLS `EXPLAIN` из `T27`, диагностику readiness из `T26`, и scoped-прогоны затронутых модулей/пакетов.

---

## 2. Предусловия и обязательное чтение

### Предусловия
- Все 7 задач Wave 7 завершены и прошли ревью:
  - `plan/core-ench/evidence/T26.json` (`status === "done"`)
  - `plan/core-ench/evidence/T27.json` (`status === "done"`)
  - `plan/core-ench/evidence/T28.json` (`status === "done"`)
  - `plan/core-ench/evidence/T29.json` (`status === "done"`)
  - `plan/core-ench/evidence/T30.json` (`status === "done"`)
  - `plan/core-ench/evidence/T31.json` (`status === "done"`)
  - `plan/core-ench/evidence/T32.json` (`status === "done"`)
- Если хотя бы одна задача Wave 7 имеет `status !== "done"` или провалила `plan-check --verify-evidence`, барьер `T33` обязан немедленно остановиться и записать `status: "blocked"` с указанием блокирующего `task_id`.

### Обязательное чтение перед выполнением
1. `plan/core-ench/specs/S00-execution-contract.md` — §§1–5 (особенно §4 «Правила барьерных задач»).
2. `plan/core-ench/inventory/generated-files.json` — полный раскрытый перечень 108 разрешённых `GEN`-файлов.
3. Все 7 квитанций Wave 7:
   - `plan/core-ench/evidence/T26.json`
   - `plan/core-ench/evidence/T27.json`
   - `plan/core-ench/evidence/T28.json`
   - `plan/core-ench/evidence/T29.json`
   - `plan/core-ench/evidence/T30.json`
   - `plan/core-ench/evidence/T31.json`
   - `plan/core-ench/evidence/T32.json`

---

## 3. Строгий `write_scope` и границы

### Разрешено изменять (`modify`, строго из `plan/core-ench/write-scopes.json`)
- `uses_gen_set: true` — разрешено изменять **исключительно** файлы из явного 108-элементного списка `files[]` в `plan/core-ench/inventory/generated-files.json` (`AGENTS.md`, `CLAUDE.md`, `apps/<service>/bootstrap/catalog/{capabilities,data-ownership,modules}.json` для 12 owner-сервисов, `architecture/generated/dependencies.json`, `architecture/generated/modules/<Module>.json` для 21 модуля, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, `compose.prod.files.yaml`, `compose.prod.yaml`, `contracts/<owner>/http/v1/openapi.generated.json` и `asyncapi.generated.json`, `docs/architecture/reference/module-map.md`, `modules/<service>/<Module>/CONTEXT.md` для 21 модуля).
- Дополнительный список `modify` сверх `GEN` в `plan/core-ench/write-scopes.json`: `[]` (пуст).

### Разрешено создавать (`create`, строго из `plan/core-ench/write-scopes.json`)
- `[]` (пуст — барьер `T33` не создаёт новых исходных или тестовых файлов).

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T33.json`

### Только для чтения (`read_scope`, строго из `plan/core-ench/write-scopes.json`)
- `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- **ЗАПРЕЩЕНО** «тихо чинить» баги бизнес-кода, миграций, тестов, CLI-утилит в каталоге `tools/bin/` или шасси в каталоге `packages/` внутри барьерной задачи `T33` (`S00` §4 п.4)! При обнаружении любого дефекта в коде Wave 7 барьер фиксирует `status: "blocked"` в `plan/core-ench/evidence/T33.json` с точным указанием задачи-владельца (`T26`..`T32`) и останавливается.
- Файлы `composer.lock` в каталогах приложений `apps/` (в Wave 7 ни один `composer.json` не менялся; в `plan/core-ench/write-scopes.json` для `T33` `modify` пуст!).
- `architecture/manifests/data-ownership.json` (не входит в `plan/core-ench/inventory/generated-files.json`).
- `compose.yaml` (очищен в `T31`, не является `GEN`-файлом).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Верифицировать все 7 квитанций Wave 7 и собрать `canonical_metadata_deltas`
1. Запустить валидатор квитанций для каждой задачи Wave 7:
   ```bash
   for id in T26 T27 T28 T29 T30 T31 T32; do
     php tools/bin/plan-check --verify-evidence "$id"
   done
   ```
2. Прочитать `canonical_metadata_deltas` из `plan/core-ench/evidence/T26.json`..`T32.json` и составить сводный список всех дельт с `target_barrier === "T33"`. Ожидаемые `canonical_metadata_deltas` от Wave 7:
   - от `T26`: проверка матрицы БД/диагностики readiness (`tools/bin/db matrix` / `tools/tests/delivery-diagnostics.php`, метаданные каталогов readiness);
   - от `T27`: новая миграция `2026_11_30_000800_enable_calendar_day_rls.php` в `SchoolOrg` → `php tools/bin/workspace manifest --write`, `php tools/bin/workspace check`, верификация квитанции `storage/hybrid/modernization/T27/rls-explain.json` (`InitPlan` + индекс по `school_id`);
   - от `T28`: новые классы в `packages/wire` и `packages/runtime` → проверка `php tools/bin/workspace check` и совместимости пакетов `wire` + `runtime`;
   - от `T29`: новые контракты `ConditionalFileWrite`, `ConditionalWriteResult` и консольная команда `files:verify-recovery` в `Files` → `php tools/bin/workspace manifest --write` (обновляет `architecture/generated/modules/Files.json`, `modules/files/Files/CONTEXT.md`, `apps/files/bootstrap/catalog/*.json`);
   - от `T30`: новые горизонтальные Deptrac конфиги + `noImplicitQueryBuilderCall: true` → сквозная проверка `php tools/tests/module-boundary-ratchet.php` и `php tools/tests/isolation-gate.php` поверх объединённого дерева Wave 7;
   - от `T31`: удаление `writeComposeProfiles()` и очистка `compose.yaml` → сквозная проверка `W10` (`php tools/bin/new-service --check` и `php tools/bin/workspace check`);
   - от `T32`: per-operation `impact` → проверка `php tools/tests/impact-operation-selection.php`.

### Шаг 2. Выполнить регенерацию `GEN`-файлов
Выполнить детерминированную регенерацию манифестов и проверку контрактов:
```bash
php tools/bin/workspace manifest --write
php tools/bin/workspace manifest --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check
```
- Если `contracts export --check` сигнализирует о дрейфе `openapi.generated.json` / `asyncapi.generated.json` (которые входят в `plan/core-ench/inventory/generated-files.json`), выполнить `php tools/bin/contracts export --write`, затем повторно `php tools/bin/contracts export --check` и `php tools/bin/contracts check`.
- **Важно по `architecture/generated/ast-facts/*.json`:** проверить, включены ли файлы `ast-facts/*.json` в `plan/core-ench/inventory/generated-files.json` (в базовом снимке их нет в 108 файлах — они gitignored или обновляются отдельно; если `git status --porcelain` показывает untracked/modified файл за пределами `plan/core-ench/inventory/generated-files.json`, НЕ оставлять грязных файлов вне `write_scope` `T33`!).

### Шаг 3. Проверить сквозную согласованность результатов Wave 7
1. **Проверка `W10` (`T31`):** убедиться, что `php tools/bin/new-service --check` и `php tools/bin/workspace check` завершаются с exit code `0`, подтверждая чистоту `compose.yaml`.
2. **Проверка RLS `EXPLAIN` (`T27`):** убедиться, что в `plan/core-ench/evidence/T27.json` и `storage/hybrid/modernization/T27/rls-explain.json` зафиксирован план PostgreSQL 16 с `InitPlan` и индексным сканированием под реальным `school_runtime` (`rolsuper = false`, `rolbypassrls = false`), и прогнать `php tools/tests/school-rls-policy.php` поверх объединённого состояния Wave 7.
3. **Проверка readiness-каталогов и диагностики (`T26` + `T28`):** прогнать `php tools/tests/delivery-diagnostics.php`, `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit'` и `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_wire --entrypoint bash tools -c 'cd packages/wire && vendor/bin/phpunit'` — убедиться, что правки `T26` (`CarrierMetrics`, `ReadinessController`) и `T28` (`CorrelationContext`, `CorrelationId`, `WireDeadline`, `RuntimeServiceProvider`) в `packages/runtime` полностью совместимы вместе!
4. **Проверка `Files` (`T29`):** прогнать `tools/bin/suite files Files integration --filter=FileRecoveryVerificationTest`.
5. **Проверка горизонтальных границ (`T30`) и per-operation `impact` (`T32`):** прогнать `php tools/tests/module-boundary-ratchet.php` (после всех правок Wave 7 в `SchoolOrg` и `Files` — убедиться, что `T27` и `T29` не внесли новых кросс-модульных нарушений!) и `php tools/tests/impact-operation-selection.php`.

### Шаг 4. Проверить строгий diff барьера и записать `plan/core-ench/evidence/T33.json`
1. Выполнить `php tools/bin/plan-check --verify-diff T33` — убедиться, что **каждый** изменённый файл входит строго в `plan/core-ench/inventory/generated-files.json` (плюс `plan/core-ench/evidence/T33.json`).
2. Записать `plan/core-ench/evidence/T33.json` по схеме `S00` §2, перечислив:
   - все обработанные `canonical_metadata_deltas` Wave 7 (в поле `reviewer_traps_verified` и `checks`);
   - все фактически обновлённые `GEN`-файлы в `modified_files`;
   - `canonical_metadata_deltas: []` (барьер закрыл накопленные дельты Wave 7).
3. Выполнить `php tools/bin/plan-check --verify-evidence T33` и `php tools/bin/plan-check --all`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

### Сохраняется без изменений поведения
- Все существующие тесты и бизнес-код репозитория не модифицируются в барьерной задаче `T33`.
- Все 7 квитанций `plan/core-ench/evidence/T26.json`..`T32.json` сохраняются без изменений.

### Намеренно обновляется
- Только сгенерированные артефакты из `plan/core-ench/inventory/generated-files.json`, действительно изменившиеся в результате `php tools/bin/workspace manifest --write` (и при необходимости `contracts export --write`), плюс `plan/core-ench/evidence/T33.json`.

---

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T33

# 1. Валидация всех 7 квитанций Wave 7
for id in T26 T27 T28 T29 T30 T31 T32; do
  php tools/bin/plan-check --verify-evidence "$id"
done 2>&1 | tee storage/hybrid/modernization/T33/wave7-evidence-check.log

# 2. Регенерация GEN и проверка целостности workspace (включая W10) и контрактов
php tools/bin/workspace manifest --write \
  2>&1 | tee storage/hybrid/modernization/T33/workspace-manifest-write.log
php tools/bin/workspace manifest --check \
  2>&1 | tee storage/hybrid/modernization/T33/workspace-manifest-check.log
php tools/bin/workspace check \
  2>&1 | tee storage/hybrid/modernization/T33/workspace-check.log
php tools/bin/contracts check \
  2>&1 | tee storage/hybrid/modernization/T33/contracts-check.log
php tools/bin/contracts export --check \
  2>&1 | tee storage/hybrid/modernization/T33/contracts-export-check.log

# 3. Кросс-проверка объединённого состояния Wave 7 (T26+T28 runtime/wire, T27 RLS, T29 Files, T30 Deptrac, T32 impact)
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit' \
  2>&1 | tee storage/hybrid/modernization/T33/package-runtime.log
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_wire --entrypoint bash tools -c 'cd packages/wire && vendor/bin/phpunit' \
  2>&1 | tee storage/hybrid/modernization/T33/package-wire.log
php tools/tests/delivery-diagnostics.php \
  2>&1 | tee storage/hybrid/modernization/T33/delivery-diagnostics.log
php tools/tests/school-rls-policy.php \
  2>&1 | tee storage/hybrid/modernization/T33/school-rls-policy.log
tools/bin/suite files Files integration --filter=FileRecoveryVerificationTest \
  2>&1 | tee storage/hybrid/modernization/T33/files-recovery.log
php tools/tests/module-boundary-ratchet.php \
  2>&1 | tee storage/hybrid/modernization/T33/module-boundary-ratchet.log
php tools/tests/impact-operation-selection.php \
  2>&1 | tee storage/hybrid/modernization/T33/impact-operation-selection.log

# 4. Финальная валидация diff барьера и квитанции T33
php tools/bin/plan-check --verify-diff T33 \
  2>&1 | tee storage/hybrid/modernization/T33/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T33 \
  2>&1 | tee storage/hybrid/modernization/T33/plan-check-evidence.log
```

### Ожидаемые результаты
- Все команды завершаются с exit code `0`, `skipped = 0`.
- `workspace check` проходит без ошибок `W1..W10`.
- `package runtime` проходит после совместной интеграции `T26` и `T28`.
- `module-boundary-ratchet.php` проходит поверх всех изменений Wave 7.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Барьер обновляет только детерминированные сгенерированные метаданные (`GEN`-множество) и не вносит ручных изменений в исполняемый код.
- **Безопасный откат:**
  - Любые изменения `GEN`-файлов полностью воспроизводимы повторным запуском `php tools/bin/workspace manifest --write` и могут быть безопасно откачены одним коммитом барьера `T33`.

---

## 8. Ловушки ревьюера

Чеклист обязательной проверки для `plan/core-ench/evidence/T33.json` (`reviewer_traps_verified`):

- [ ] Все 7 квитанций Wave 7 (`T26`..`T32`) имеют `status === "done"` и проходят `php tools/bin/plan-check --verify-evidence`.
- [ ] В `T33` не отредактировано ни одного файла бизнес-кода, миграций, тестов или `tools/bin/*` — `git diff --name-only` содержит строго подмножество `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T33.json`.
- [ ] Все накопленные `canonical_metadata_deltas` с `target_barrier === "T33"` из квитанций `T26`..`T32` обработаны и отражены в `plan/core-ench/evidence/T33.json`.
- [ ] `php tools/bin/workspace check` (включая обновлённое правило `W10` из `T31`) и `php tools/bin/contracts check` завершаются с exit code `0`.
- [ ] Подтверждена совместная работоспособность `T26` + `T28` в `packages/runtime` (`docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit'` + `delivery-diagnostics.php`).
- [ ] Подтверждена валидность RLS `EXPLAIN` (`InitPlan` + индекс по `school_id` под `school_runtime`) из `T27` и прогон `school-rls-policy.php` поверх объединённого дерева.
- [ ] Подтверждён зелёный прогон `module-boundary-ratchet.php` поверх всех правок Wave 7 (ни `T27`, ни `T29` не внесли новых кросс-модульных нарушений).
