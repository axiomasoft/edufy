---
id: T41
slug: integrate-production-and-release-evidence
wave: 10
kind: barrier
depends_on: [T34, T35, T36, T37, T38, T39, T40]
specs: [S00]
audits: [OPS, WIRE, OUT, DEV, CTX, BOUND]
evidence: plan/core-ench/evidence/T41.json
log_dir: storage/hybrid/modernization/T41
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T41: Интеграционный барьер Wave 9 — синхронизация `GEN`, Compose (14 HTTP), `AGENTS.md`/`CLAUDE.md`, `ast-facts` и release receipts

## 1. Цель и наблюдаемый дефект

По завершении параллельной source-волны 9 (`T34`–`T40`) в репозитории накоплены отложенные `canonical_metadata_deltas` для `GEN`-артефактов из `plan/core-ench/inventory/generated-files.json`, которые намеренно не трогались в source-задачах ради строгой непересекаемости `write_scope`:

1. **От `T34` (`tools/bin/compose-prod`):** сгенерированные файлы `compose.prod.yaml` и `compose.prod.files.yaml` (входят в `plan/core-ench/inventory/generated-files.json:69-70`) ещё не содержат `PHP_FPM_PM_MAX_CHILDREN` для BFF (`admin-http`, `student-http`), лимит `768M` для `school-http`/`content-http`, `PHP_MEMORY_LIMIT` и `TRUSTED_PROXY=local`. Из-за этого строгий `tools/bin/compose-prod --check` и дефолтный `bash tools/tests/compose-prod-hardening.sh` ждут регенерации на барьере `T41`.
2. **От `T39` (`.ai/guidelines/agent-entrypoint.md` и `scripts/build-agent-docs.sh`):** сгенерированные файлы `AGENTS.md` и `CLAUDE.md` (входят в `plan/core-ench/inventory/generated-files.json:7-8`) отстают от обновлённого `.ai/guidelines/agent-entrypoint.md` (L1/L2 `tools/bin/ctx`), из-за чего строгий `bash tools/tests/docs-check.sh` (без флага `EDUFY_DOCS_CHECK_SYNC_COPY=1`) ждёт запуска `bash scripts/build-agent-docs.sh` на барьере `T41`.
3. **От `T35` (`AiCore` `RunRequestObservations`), `T36` (Outbox миграция `2026_11_30_000900_add_carrier_traceparent.php` и `integration.appendevt`/`lockdelivery`), `T37` (`image-build-policy.json` + `image-attestations.php`), `T38` (`binding_mode` в `tools/bin/test`, `release-admit`, `release-acceptance.json`), `T40` (`oasdiff-check.sh`):** требуется синхронизация workspace-манифестов (`architecture/generated/`, `apps/*/bootstrap/catalog/`, `modules/*/*/CONTEXT.md` из `plan/core-ench/inventory/generated-files.json`), обновление `ast-facts` и совместная сквозная проверка стыка `T37` + `T38` (`release-admit --attestations-dir` + `--acceptance-receipt`) и всех гейтов Wave 9.

**Цель барьера `T41`:** проверить готовность всех 7 предшествующих квитанций (`T34`–`T40`), выполнить все накопленные генераторы строго в рамках `GEN`-набора `plan/core-ench/inventory/generated-files.json`, перевести все проверки Wave 9 из pre-barrier режима в строгий дефолтный зелёный статус и закрыть волну 9 перед стартом волны 11 (`T42`–`T44`).

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §3, §4 (правила барьерных задач: запрет «тихих починок» бизнес-кода за пределами `GEN`!), §5.
- `plan/core-ench/execution.json` — запись `T41` (`depends_on: [T34, T35, T36, T37, T38, T39, T40]`, `verify_commands`).
- `plan/core-ench/write-scopes.json` — запись `T41` (`kind: barrier`, `uses_gen_set: true`, `modify: []`, `create: []`).
- `read_scope`:
  - `plan/core-ench/inventory/generated-files.json` (точный исчерпывающий список из 122 `GEN`-файлов).
- Прочитать **все 7 квитанций предшествующей волны 9** и убедиться, что у каждой `status === "done"` и нет `skipped`/`failed` проверок:
  - `plan/core-ench/evidence/T34.json`
  - `plan/core-ench/evidence/T35.json`
  - `plan/core-ench/evidence/T36.json`
  - `plan/core-ench/evidence/T37.json`
  - `plan/core-ench/evidence/T38.json`
  - `plan/core-ench/evidence/T39.json`
  - `plan/core-ench/evidence/T40.json`

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- **Только файлы из явного `GEN`-реестра `plan/core-ench/inventory/generated-files.json`** (`uses_gen_set: true`, 122 путей: `AGENTS.md`, `CLAUDE.md`, `compose.prod.yaml`, `compose.prod.files.yaml`, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, `architecture/generated/dependencies.json`, 21 файл `architecture/generated/modules/<Module>.json`, 36 файлов `apps/<service>/bootstrap/catalog/{capabilities,data-ownership,modules}.json`, 22 файла `contracts/<owner>/{events/asyncapi,http/v1/openapi}.generated.json`, `docs/architecture/reference/module-map.md`, 21 файл `modules/<service>/<Module>/CONTEXT.md`).
- Дополнительных `modify`-путей вне `plan/core-ench/inventory/generated-files.json`: **нет (`[]`)**.

### Разрешено создать (`create`)
- Дополнительных `create`-путей: **нет (`[]`)**.

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T41.json`

### Только для чтения (`read_scope`)
- `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- **СТРОГО ЗАПРЕЩЕНО в барьере `T41` «тихо чинить» исходный код** в `packages/`, `modules/`, `apps/` (кроме `bootstrap/catalog/` из `plan/core-ench/inventory/generated-files.json`), `tools/`, `docker/`, `.claude/`, `.ai/guidelines/`, `.github/`!
- Если любая генерация или проверка обнаруживает дефект в коде одной из задач `T34`–`T40` → барьер `T41` **обязан остановиться**, не трогать исходный код вне `GEN`, и записать в `plan/core-ench/evidence/T41.json` `"status": "blocked"` с точным указанием задачи-владельца (`T34`..`T40`), команды и пути к логу ошибки (`S00` §4.4).
- **НЕ редактировать файлы `composer.lock` в сервисах `apps/`** (в волне 9 ни один `composer.json` не менялся; в `plan/core-ench/write-scopes.json` для `T41` `modify: []`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Верификация всех 7 квитанций волны 9 и сбор `canonical_metadata_deltas`
1. Прогнать `php tools/bin/plan-check --verify-evidence TXX` для каждой задачи `T34`, `T35`, `T36`, `T37`, `T38`, `T39`, `T40`.
2. Собрать и сверить все `canonical_metadata_deltas`, адресованные `"target_barrier": "T41"`:
   - **`T34`** (`compose_prod_regenerate`): `php tools/bin/compose-prod --write`, `php tools/bin/compose-prod --write --files`, `bash tools/tests/compose-prod-hardening.sh`.
   - **`T35`** (`ast_facts_and_manifests`): `php tools/bin/workspace manifest --write`, `php tools/bin/isolation ai --emit-ast-facts`.
   - **`T36`** (`outbox_migration_and_integration_schema`): `php tools/bin/workspace manifest --write`, `php tools/bin/workspace check`.
   - **`T37`** (`image_build_policy_manifest`): `php tools/bin/workspace check`, `bash tools/tests/image-attestations.sh`.
   - **`T38`** (`release_admission_integration`): `php tools/tests/binding-evidence.php`, `bash tools/tests/release-admit.sh`, `bash tools/tests/release-acceptance-receipts.sh`.
   - **`T39`** (`agent_docs_regenerate`): `bash scripts/build-agent-docs.sh`, `bash tools/tests/docs-check.sh`.
   - **`T40`** (`contract_gate_verification`): `php tools/bin/contracts check`, `php tools/bin/contracts export --check`, `bash tools/tests/oasdiff-gate.sh`.
3. Если хотя бы одна из квитанций `T34`–`T40` отсутствует, невалидна или имеет `status !== "done"` — немедленно остановиться и зафиксировать `status: "blocked"` в `plan/core-ench/evidence/T41.json`.

### Шаг 2. Выполнить все накопленные `GEN`-генераторы в детерминированном порядке
Выполнить строго в следующем порядке (логируя каждый шаг в `storage/hybrid/modernization/T41/`):
1. Пересобрать `AGENTS.md` и `CLAUDE.md` (закрывает дельту `T39`):
   ```bash
   bash scripts/build-agent-docs.sh
   ```
   Убедиться, что размер `AGENTS.md` строго `<= 2048` байт и нативные секции `CLAUDE.md` (SwissKnifeMan hub + mAInd healthcheck) сохранены нетронутыми.
2. Пересобрать production Compose файлы для всех 14 HTTP-сервисов (закрывает дельту `T34`):
   ```bash
   php tools/bin/compose-prod --write
   php tools/bin/compose-prod --write --files
   ```
3. Пересобрать workspace-манифесты, `CONTEXT.md` и сервисные каталоги (закрывает дельты `T35`, `T36`):
   ```bash
   php tools/bin/workspace manifest --write
   ```
4. Обновить `ast-facts` для сервиса `ai` (если `architecture/generated/ast-facts/ai.json` используется в `ctx`/`impact` — проверить, не нарушает ли это `plan-check --verify-diff T41`, т.к. `ast-facts` либо gitignored, либо входит в `GEN`; если `ast-facts/*.json` отслеживается git и не указан в `plan/core-ench/inventory/generated-files.json`, проверить `git status` до записи квитанции!).

### Шаг 3. Выполнить полную кросс-задачную верификацию Wave 9 (в строгих дефолтных режимах!)
1. **Строгая проверка `AGENTS.md`, `CLAUDE.md` и drift gate (`T39` + `T41`):**
   - Запустить `bash tools/tests/docs-check.sh` **БЕЗ** переменной `EDUFY_DOCS_CHECK_SYNC_COPY=1`! Должен пройти с `exit 0`.
   - Запустить `php tools/bin/docs-check` на реальном рабочем дереве → `docs-check: OK`.
2. **Строгая проверка `compose.prod.yaml` и `compose.prod.files.yaml` (`T34` + `T41`):**
   - Запустить `bash tools/tests/compose-prod-hardening.sh` **БЕЗ** переменной `EDUFY_COMPOSE_RENDER_TMP=1`! Должен пройти с `exit 0`, включая `compose-prod --check` и `compose-prod --check --files`, 14 HTTP `PHP_FPM_PM_MAX_CHILDREN`, `768M` на `school-http`/`content-http`, `TRUSTED_PROXY=local`, `SIGQUIT`/`SIGTERM`, dir-mount secrets и Redis AOF `noeviction`.
3. **Архитектура и контракты (`T36` + `T40` + `T41`):**
   - `php tools/bin/workspace check`
   - `php tools/bin/workspace manifest --check`
   - `php tools/bin/contracts check`
   - `php tools/bin/contracts export --check`
   - `bash tools/tests/oasdiff-gate.sh`
4. **Интеграция `T37` + `T38` (Supply Chain Attestations + Binding Evidence Admission):**
   - `bash tools/tests/image-attestations.sh`
   - `php tools/tests/binding-evidence.php`
   - `bash tools/tests/release-admit.sh`
   - `bash tools/tests/release-acceptance-receipts.sh`
   - Дополнительно проверить сквозной вызов `tools/bin/release-admit` с **обоими** флагами `--acceptance-receipt=...` и `--attestations-dir=...` на тестовой фикстуре (временная папка в `storage/hybrid/modernization/T41/scratch-admit`, очищается после проверки), подтверждая реальную стыковку `T37` (`image-attestations.php`) и `T38` (`release-admit`)!
5. **Affected Scoped Suites (`T34`, `T35`, `T36`):**
   - `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit'`
   - `docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_kernel --entrypoint bash tools -c 'cd packages/kernel && vendor/bin/phpunit'`
   - `tools/bin/suite ai AiCore integration --filter='RunRequestWireTest|RunRequestBudgetTest'`
   - `php tools/tests/carrier-tracing.php`
   - `bash tools/tests/outbox-transport.sh`

### Шаг 4. Проверить дифф и оформить `plan/core-ench/evidence/T41.json`
1. Прогнать `php tools/bin/plan-check --verify-diff T41` — подтвердить, что **100% изменённых файлов** в коммите/диффе `T41` входят в `plan/core-ench/inventory/generated-files.json` (плюс `plan/core-ench/evidence/T41.json`).
2. Записать `plan/core-ench/evidence/T41.json` со всеми `checks[]`, `modified_files[]`, пустым `created_files: []`, `canonical_metadata_deltas: []` (все дельты волны 9 поглощены!), и заполненным `reviewer_traps_verified[]`.
3. Прогнать `php tools/bin/plan-check --verify-evidence T41` и `php tools/bin/plan-check --all`.

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **В барьере `T41` тесты не редактируются** (`modify: []`, `create: []` за пределами `GEN`).
- Все существующие и новые проверки волн 1–9 обязаны пройти в **строгом дефолтном режиме** (без каких-либо pre-barrier флагов).

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T41` и выполнить:

```bash
# 1. Проверка квитанций предшественников Wave 9
for t in T34 T35 T36 T37 T38 T39 T40; do
  php tools/bin/plan-check --verify-evidence "$t"
done 2>&1 | tee storage/hybrid/modernization/T41/predecessors-evidence.log

# 2. Канонические команды из execution.json (генерация + строгая проверка)
bash scripts/build-agent-docs.sh 2>&1 | tee storage/hybrid/modernization/T41/build-agent-docs.log
php tools/bin/workspace manifest --write 2>&1 | tee storage/hybrid/modernization/T41/workspace-manifest-write.log
php tools/bin/compose-prod --write 2>&1 | tee storage/hybrid/modernization/T41/compose-prod-write.log
php tools/bin/compose-prod --write --files 2>&1 | tee storage/hybrid/modernization/T41/compose-prod-write-files.log
php tools/bin/workspace check 2>&1 | tee storage/hybrid/modernization/T41/workspace-check.log
bash tools/tests/docs-check.sh 2>&1 | tee storage/hybrid/modernization/T41/docs-check.log

# 3. Кросс-задачные строгие проверки Wave 9
bash tools/tests/compose-prod-hardening.sh 2>&1 | tee storage/hybrid/modernization/T41/compose-prod-hardening.log
php tools/bin/contracts check && php tools/bin/contracts export --check 2>&1 | tee storage/hybrid/modernization/T41/contracts-check.log
bash tools/tests/oasdiff-gate.sh 2>&1 | tee storage/hybrid/modernization/T41/oasdiff-gate.log
bash tools/tests/image-attestations.sh 2>&1 | tee storage/hybrid/modernization/T41/image-attestations.log
php tools/tests/binding-evidence.php 2>&1 | tee storage/hybrid/modernization/T41/binding-evidence.log
bash tools/tests/release-admit.sh 2>&1 | tee storage/hybrid/modernization/T41/release-admit.log
bash tools/tests/release-acceptance-receipts.sh 2>&1 | tee storage/hybrid/modernization/T41/release-acceptance-receipts.log

# 4. Affected runtime/module/carrier suites
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_runtime --entrypoint bash tools -c 'cd packages/runtime && vendor/bin/phpunit' 2>&1 | tee storage/hybrid/modernization/T41/package-runtime.log
docker compose -f docker/compose.tools.yaml run --rm -T -e TEST_RUN_ID=plan_kernel --entrypoint bash tools -c 'cd packages/kernel && vendor/bin/phpunit' 2>&1 | tee storage/hybrid/modernization/T41/package-kernel.log
tools/bin/suite ai AiCore integration --filter='RunRequestWireTest|RunRequestBudgetTest' 2>&1 | tee storage/hybrid/modernization/T41/aicore-integration.log
php tools/tests/carrier-tracing.php 2>&1 | tee storage/hybrid/modernization/T41/carrier-tracing.log
bash tools/tests/outbox-transport.sh 2>&1 | tee storage/hybrid/modernization/T41/outbox-transport.log

# 5. Финальная валидация границ барьера и всего плана
php tools/bin/plan-check --verify-diff T41 2>&1 | tee storage/hybrid/modernization/T41/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T41 2>&1 | tee storage/hybrid/modernization/T41/plan-check-evidence.log
php tools/bin/plan-check --all 2>&1 | tee storage/hybrid/modernization/T41/plan-check-all.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `wc -c AGENTS.md` строго `<= 2048`.
- `compose.prod.yaml` и `compose.prod.files.yaml` проходят `compose-prod --check` и `compose-prod --check --files`.
- `docs-check.sh` проходит в строгом дефолтном режиме без `EDUFY_DOCS_CHECK_SYNC_COPY=1`.
- `plan-check --verify-diff T41` подтверждает 0 правок вне `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T41.json`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Все сгенерированные артефакты строго детерминированы своими исходниками (повторный запуск генераторов даёт пустой `git diff`).
  - Нативные секции `CLAUDE.md` (после `<!-- edufy:agent-entrypoint:end -->`) сохранены полностью.
- **Безопасный откат:**
  - Повторный откат барьера сводится к `git checkout` изменённых файлов из `plan/core-ench/inventory/generated-files.json` и удалению `plan/core-ench/evidence/T41.json` (если требуется откатить саму волну 9 — откатывать source-задачи `T34`–`T40` по отдельности).

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T41.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] Проверены все 7 квитанций `plan/core-ench/evidence/T34.json`–`T40.json`: у каждой `status === "done"`, `0` `skipped`/`failed` проверок, и все их `canonical_metadata_deltas` исполнены.
- [ ] `T41` не изменил ни одного файла за пределами `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T41.json` (подтверждено `php tools/bin/plan-check --verify-diff T41`; никаких «тихих починок» бизнес-кода!).
- [ ] `bash tools/tests/compose-prod-hardening.sh` выполнен в строгом дефолтном режиме (без `EDUFY_COMPOSE_RENDER_TMP=1`) и прошёл `exit 0` против реальных `compose.prod.yaml` и `compose.prod.files.yaml`.
- [ ] `bash tools/tests/docs-check.sh` выполнен в строгом дефолтном режиме (без `EDUFY_DOCS_CHECK_SYNC_COPY=1`) и прошёл `exit 0`, а размер `AGENTS.md <= 2048` байт.
- [ ] Повторный запуск генераторов (`build-agent-docs.sh`, `workspace manifest --write`, `compose-prod --write`, `compose-prod --write --files`) идемпотентен (`git diff` не меняется).
- [ ] Сквозная стыковка `T37` (`image-attestations.php`) + `T38` (`release-admit --acceptance-receipt --attestations-dir`) подтверждена, и `oasdiff-gate.sh` + `contracts check` зелёные.
