---
id: T45
slug: integrate-chassis-and-final-artifacts
wave: 12
kind: barrier
depends_on: [T42, T43, T44]
specs: [S00]
audits: [CRM, OPS]
evidence: plan/core-ench/evidence/T45.json
log_dir: storage/hybrid/modernization/T45
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T45: Интеграционный барьер Wave 11 — финальная синхронизация `GEN`, manifests, contracts и build inputs

## 1. Цель и наблюдаемый дефект

Выполнить завершающую интеграционную синхронизацию после параллельной source-волны 11 (`T42`, `T43`, `T44`), объединить накопленные `canonical_metadata_deltas`, привести все сгенерированные артефакты (`plan/core-ench/inventory/generated-files.json`, 108 файлов) в 100% согласованное состояние и доказать прохождение всех архитектурных, контрактных и скоуп-проверок перед финальной квалификацией `T46`.

Наблюдаемый интеграционный разрыв после волны 11 (по архитектуре `S00` §4):
1. Source-задачи `T42` (`ScopeDescriptor` + `ChassisProductLiteralTest` + `architecture/manifests/chassis-product-literals-baseline.json`), `T43` (`DocumentationController` + `PrivateDocumentation` + `docker/nginx/documentation-internal.conf` + `docker/app.Dockerfile`) и `T44` (`tools/bin/core-benchmark` + `architecture/manifests/core-benchmark-scenarios.json`) выполнялись изолированно и по контракту `S00` §2–§3 **не имели права** трогать `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`.
2. Без выполнения барьера `T45` каталоги `apps/<service>/bootstrap/catalog/`, `architecture/generated/`, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, `docs/architecture/reference/module-map.md`, а также AST-факты и `CONTEXT.md` могут отставать от изменений волны 11.
3. Кроме того, в волне 11 `T44` (benchmark harness) и `T43` (Identity `X-Accel-Redirect`) выполнялись параллельно — именно на барьере `T45` впервые подтверждается их совместная работа (`core-benchmark run --scenario=identity_docs_accel` поверх реального `PrivateDocumentation` из `T43`) и полное прохождение `tools/bin/gate` с новым ratchet-тестом `ChassisProductLiteralTest.php` из `T42`.

## 2. Предусловия и обязательное чтение

### Предусловия (проверяются fail-closed в Шаге 1)
- Все три задачи волны 11 завершены и имеют `"status": "done"` и `0` пропущенных проверок:
  - `plan/core-ench/evidence/T42.json`
  - `plan/core-ench/evidence/T43.json`
  - `plan/core-ench/evidence/T44.json`
- Предшествующий барьер `T41` имеет `"status": "done"` в `plan/core-ench/evidence/T41.json`.

### Обязательное чтение перед выполнением
1. `plan/core-ench/specs/S00-execution-contract.md` (§2, §3, §4, §5 — строгие правила барьерных задач, потребление `canonical_metadata_deltas`, абсолютный запрет «тихих правок» бизнес-кода вне `GEN`).
2. `plan/core-ench/inventory/generated-files.json` (точный перечень из 108 разрешённых `GEN`-файлов).
3. Квитанции волны 11:
   - `plan/core-ench/evidence/T42.json` (раздел `canonical_metadata_deltas`)
   - `plan/core-ench/evidence/T43.json` (раздел `canonical_metadata_deltas`)
   - `plan/core-ench/evidence/T44.json` (раздел `canonical_metadata_deltas`).

## 3. Строгий `write_scope` и границы

Список скопирован 1-в-1 из `plan/core-ench/write-scopes.json` для `T45` (`kind: barrier`, `uses_gen_set: true`):

### Разрешено модифицировать (`modify`)
- Явных не-`GEN` файлов в `modify` нет (`[]`).
- **Единственный разрешённый набор модифицируемых файлов** — явный перечень из 108 сгенерированных файлов в `plan/core-ench/inventory/generated-files.json` (`uses_gen_set: true`), а именно:
  - `AGENTS.md`, `CLAUDE.md`
  - 36 каталогов сервисов `apps/<service>/bootstrap/catalog/{capabilities,data-ownership,modules}.json` (12 owner-сервисов, перечень в `plan/core-ench/inventory/generated-files.json:9-44`)
  - `architecture/generated/dependencies.json` и 21 файл `architecture/generated/modules/<Module>.json` (`plan/core-ench/inventory/generated-files.json:45-66`)
  - `architecture/manifests/modules.json`, `architecture/manifests/profiles.json` (`plan/core-ench/inventory/generated-files.json:67-68`)
  - `compose.prod.files.yaml`, `compose.prod.yaml` (`plan/core-ench/inventory/generated-files.json:69-70`)
  - 22 контрактных файла `contracts/<owner>/{events/asyncapi,http/v1/openapi}.generated.json` (`plan/core-ench/inventory/generated-files.json:71-92`)
  - `docs/architecture/reference/module-map.md` (`plan/core-ench/inventory/generated-files.json:93`)
  - 21 файл `modules/<service>/<Module>/CONTEXT.md` (`plan/core-ench/inventory/generated-files.json:94-114`).

### Разрешено создать (`create`)
- *(список пуст — `[]`)*

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T45.json`

### Дополнительное чтение (`read_scope`)
- `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- **КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО** редактировать любой исходный код PHP/Bash/Dockerfile/Nginx/JSON за пределами списка `plan/core-ench/inventory/generated-files.json` (включая `packages/`, `modules/` кроме `CONTEXT.md`, `apps/` кроме 36 файлов `bootstrap/catalog/`, `tools/`, `docker/`, `architecture/manifests/chassis-product-literals-baseline.json`, `architecture/manifests/core-benchmark-scenarios.json`).
- **Запрещено «тихо чинить» баги (`S00` §4 правило 4):** при любой ошибке генерации, контракта, `gate` или теста барьер `T45` НЕ правит код, а немедленно фиксирует `"status": "blocked"` в `plan/core-ench/evidence/T45.json` с указанием конкретной задачи-владельца (`T42`, `T43` или `T44`), команды и пути к логу!
- Запрещено трогать `apps/<service>/composer.lock` (в волне 11 `composer.json` не менялись; `T45` не имеет `composer.lock` в `modify`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Верифицировать квитанции волны 11 и собрать `canonical_metadata_deltas`
1. Создать каталог логов: `mkdir -p storage/hybrid/modernization/T45`.
2. Проверить квитанции `T42`, `T43`, `T44` валидатором плана:
   ```bash
   php tools/bin/plan-check --verify-evidence T42 | tee storage/hybrid/modernization/T45/verify-T42.log
   php tools/bin/plan-check --verify-evidence T43 | tee storage/hybrid/modernization/T45/verify-T43.log
   php tools/bin/plan-check --verify-evidence T44 | tee storage/hybrid/modernization/T45/verify-T44.log
   ```
3. Прочитать JSON-файлы `plan/core-ench/evidence/T42.json`, `plan/core-ench/evidence/T43.json`, `plan/core-ench/evidence/T44.json` и убедиться:
   - у каждой задачи `"status": "done"`;
   - ни в одном `checks[]` нет `exit_code !== 0`, `skipped` или `not-run`;
   - извлечь все записи `canonical_metadata_deltas[]` с `"target_barrier": "T45"`:
     - от `T42` (`workspace_manifests_and_static_gates`): `workspace manifest --write`, `workspace check`, `static-arch/run.php`, `gate`;
     - от `T43` (`identity_image_and_workspace_check`): `workspace check`, `documentation-acceleration.sh`;
     - от `T44` (`benchmark_manifest_registration`): `workspace check`, `core-benchmark.php`.
   - Если хотя бы одна задача волны 11 имеет `"status": "blocked"` или не прошла `--verify-evidence` → немедленно завершить `T45` со `"status": "blocked"`.

### Шаг 2. Выполнить регенерацию `GEN`-артефактов
Выполнить канонические генераторы (при необходимости — строго те, которые обновляют файлы из `plan/core-ench/inventory/generated-files.json`):
```bash
php tools/bin/workspace manifest --write | tee storage/hybrid/modernization/T45/workspace-manifest-write.log
```
Проверить, изменились ли `compose.prod.yaml` / `compose.prod.files.yaml` или `AGENTS.md` / `CLAUDE.md` (по идее волна 11 не меняла их генераторы, но при наличии соответствующего `canonical_metadata_deltas` выполнить `php tools/bin/compose-prod --write`, `php tools/bin/compose-prod --write --files`, `bash scripts/build-agent-docs.sh`).

### Шаг 3. Проверить инварианты рабочей области, контрактов, документации и полного `gate`
Выполнить строго последовательно с записью логов в `storage/hybrid/modernization/T45/`:
```bash
php tools/bin/workspace check | tee storage/hybrid/modernization/T45/workspace-check.log
php tools/bin/contracts check | tee storage/hybrid/modernization/T45/contracts-check.log
php tools/bin/docs-check | tee storage/hybrid/modernization/T45/docs-check.log
php tools/tests/static-arch/run.php | tee storage/hybrid/modernization/T45/static-arch.log
php tools/bin/gate | tee storage/hybrid/modernization/T45/gate.log
```
Если любая из этих 5 команд завершилась с ненулевым кодом:
- Определить задачу-владельца регрессии (`T42`, `T43`, `T44` или более раннюю).
- **НЕ** исправлять код в `T45`.
- Записать `"status": "blocked"` и подробное описание в `plan/core-ench/evidence/T45.json`.

### Шаг 4. Выполнить сквозную верификацию интеграции волны 11 (joint checks)
Подтвердить совместную работу результатов `T42`, `T43` и `T44`:
1. Пакеты шасси (`T42`):
   - `php packages/kernel/vendor/bin/phpunit -c packages/kernel/phpunit.xml`
   - `php packages/runtime/vendor/bin/phpunit -c packages/runtime/phpunit.xml`
   - `TEST_RUN_ID=t45scope php tools/bin/test package runtime --suite pgsql` (на живом PG 16)
2. Ускорение приватной документации `Identity` (`T43`):
   - `tools/bin/suite identity Identity integration --filter=PrivateDocumentationTest`
   - `bash tools/tests/documentation-acceleration.sh`
3. Интеграция `T44` + `T43` (бенчмарк `identity_docs_accel` поверх реального `PrivateDocumentation` из `T43` + самотест harness-а):
   - `php tools/tests/core-benchmark.php`
   - `php tools/bin/core-benchmark run --scenario=identity_docs_accel --out=storage/hybrid/modernization/T45/identity-docs-accel.json`
   - `php tools/bin/core-benchmark run --scenario=agent_context_lookup --out=storage/hybrid/modernization/T45/agent-context-lookup.json`

### Шаг 5. Проверить чистоту `git diff` и оформить `plan/core-ench/evidence/T45.json`
1. Проверить, что изменённые файлы в `git diff --name-only` являются строгим подмножеством `plan/core-ench/inventory/generated-files.json ∪ {plan/core-ench/evidence/T45.json}`:
   ```bash
   php tools/bin/plan-check --verify-diff T45 | tee storage/hybrid/modernization/T45/plan-check-diff.log
   ```
2. Записать `plan/core-ench/evidence/T45.json` по схеме `S00` §2:
   - `modified_files`: точный фактический список изменившихся файлов из `plan/core-ench/inventory/generated-files.json` (если ни один `GEN`-файл не изменился побайтово, `modified_files: []`).
   - `created_files`: `[]`.
   - `canonical_metadata_deltas`: `[]` (все накопленные дельты волны 11 полностью поглощены на барьере `T45`; перечислить закрытые дельты в `reviewer_traps_verified`).
   - `checks`: все команды шагов 1–5 с `exit_code: 0`, фактическим `binding_mode` и `log_path` внутри `storage/hybrid/modernization/T45/`.
3. Провалидировать квитанцию и весь план:
   ```bash
   php tools/bin/plan-check --verify-evidence T45 | tee storage/hybrid/modernization/T45/plan-check-evidence.log
   php tools/bin/plan-check --all | tee storage/hybrid/modernization/T45/plan-check-all.log
   ```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- `T45` не создаёт и не изменяет ни одного тестового файла.
- Все тесты волны 11 (`ScopeDescriptorTest`, `ScopeDescriptorSqlGuardTest`, `ChassisProductLiteralTest`, `PrivateDocumentationTest`, `documentation-acceleration.sh`, `core-benchmark.php`) и все системные gates (`workspace check`, `contracts check`, `docs-check`, `static-arch/run.php`, `gate`) обязаны пройти без модификаций и без `skipped`.

## 6. Новые проверки и команды верификации

Сводный перечень обязательных команд с логами в `storage/hybrid/modernization/T45/`:

```bash
mkdir -p storage/hybrid/modernization/T45

php tools/bin/plan-check --verify-evidence T42 | tee storage/hybrid/modernization/T45/verify-T42.log
php tools/bin/plan-check --verify-evidence T43 | tee storage/hybrid/modernization/T45/verify-T43.log
php tools/bin/plan-check --verify-evidence T44 | tee storage/hybrid/modernization/T45/verify-T44.log

php tools/bin/workspace manifest --write | tee storage/hybrid/modernization/T45/workspace-manifest-write.log
php tools/bin/workspace check | tee storage/hybrid/modernization/T45/workspace-check.log
php tools/bin/contracts check | tee storage/hybrid/modernization/T45/contracts-check.log
php tools/bin/docs-check | tee storage/hybrid/modernization/T45/docs-check.log
php tools/tests/static-arch/run.php | tee storage/hybrid/modernization/T45/static-arch.log
php tools/bin/gate | tee storage/hybrid/modernization/T45/gate.log

php packages/kernel/vendor/bin/phpunit -c packages/kernel/phpunit.xml | tee storage/hybrid/modernization/T45/kernel-phpunit.log
php packages/runtime/vendor/bin/phpunit -c packages/runtime/phpunit.xml | tee storage/hybrid/modernization/T45/runtime-phpunit.log
TEST_RUN_ID=t45scope php tools/bin/test package runtime --suite pgsql | tee storage/hybrid/modernization/T45/runtime-pgsql.log
tools/bin/suite identity Identity integration --filter=PrivateDocumentationTest | tee storage/hybrid/modernization/T45/identity-docs-test.log
bash tools/tests/documentation-acceleration.sh | tee storage/hybrid/modernization/T45/documentation-acceleration.log
php tools/tests/core-benchmark.php | tee storage/hybrid/modernization/T45/core-benchmark-selftest.log
php tools/bin/core-benchmark run --scenario=identity_docs_accel --out=storage/hybrid/modernization/T45/identity-docs-accel.json | tee storage/hybrid/modernization/T45/identity-docs-accel.log
php tools/bin/core-benchmark run --scenario=agent_context_lookup --out=storage/hybrid/modernization/T45/agent-context-lookup.json | tee storage/hybrid/modernization/T45/agent-context-lookup.log

php tools/bin/plan-check --verify-diff T45 | tee storage/hybrid/modernization/T45/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T45 | tee storage/hybrid/modernization/T45/plan-check-evidence.log
php tools/bin/plan-check --all | tee storage/hybrid/modernization/T45/plan-check-all.log
```

Ожидаемый результат: `exit 0` на всех командах, `0 skipped`, чистый `git diff` строго внутри `GEN ∪ {plan/core-ench/evidence/T45.json}`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:** барьер `T45` обновляет только детерминированные сгенерированные артефакты из `plan/core-ench/inventory/generated-files.json`, полностью синхронизируя метаданные перед квалификацией `T46`.
- **Безопасный откат:** `git revert` коммита `T45` (или повторный запуск `php tools/bin/workspace manifest --write` после отката соответствующей source-задачи волны 11) полностью восстанавливает согласованное состояние `GEN`.

## 8. Ловушки ревьюера

Чеклист для `reviewer_traps_verified` в `plan/core-ench/evidence/T45.json`:
1. **Предшествующая волна полностью зелёная:** `T42`, `T43` и `T44` проверены через `plan-check --verify-evidence` и имеют `"status": "done"` без `skipped`.
2. **Все `canonical_metadata_deltas` волны 11 закрыты:** команды из `canonical_metadata_deltas` файлов `T42.json`, `T43.json`, `T44.json` выполнены и залогированы в `storage/hybrid/modernization/T45/`.
3. **Нет нелегальных правок вне `GEN`:** `plan-check --verify-diff T45` вернул `exit 0`; ни один PHP/Bash/Dockerfile исходник не редактировался «попутно» в барьере.
4. **Совместная интеграция `T43` + `T44` доказана:** сценарий `identity_docs_accel` в `core-benchmark` прошёл с `exit 0` поверх кода `T43`.
5. **Полный `tools/bin/gate` зелёный:** включая `tools/tests/static-arch/run.php` (с `ChassisProductLiteralTest` и `TenantSqlGuardMetadataSeamTest`), Deptrac, ShipMonk, PHPStan AST facts и `oasdiff` gate.
6. **Отсутствие скрытых дефектов:** если на барьере обнаружен сбой — статус строго `"blocked"` с указанием задачи-владельца (`T42`/`T43`/`T44`), а не `"done"`.
