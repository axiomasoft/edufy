---
id: T17
slug: integrate-owner-recovery-and-analysis
wave: 4
kind: barrier
depends_on: [T09, T10, T11, T12, T13, T14, T15, T16]
specs: [S00]
audits: [TX, WIRE, DB, OPS, CTX, BOUND]
evidence: plan/core-ench/evidence/T17.json
log_dir: storage/hybrid/modernization/T17
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T17: Интеграционный барьер Wave 3 — обновление `GEN`, `apps/school/composer.lock`, Compose и первичная генерация `ast-facts`

## 1. Цель и наблюдаемый дефект

По завершении параллельной волны Wave 3 (`T09`, `T10`, `T11`, `T12`, `T13`, `T14`, `T15`, `T16`) все 8 `source`-задач намеренно соблюдали `GEN`-изоляцию (`S00` §3–§4) и отложили обновление сгенерированных каталогов, `compose.prod*.yaml` и `apps/school/composer.lock` в `canonical_metadata_deltas`:

- `T09` обновила `architecture/manifests/resource-budgets.json` (добавлен `student` BFF и `idle_in_transaction` таймауты).
- `T10` добавила 9 Expand-миграций `2026_11_30_000300_expand_wire_fingerprints.php` в `ai`, `commerce`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `school`.
- `T11` добавила миграцию `school.jrn_homework_effects` и консольную команду `journal:sweep-homework-effects` в `Journal`.
- `T12` добавила миграцию `2026_11_30_000500_add_activation_custody.php` в `Showcase`.
- `T13` изменила генератор `tools/bin/compose-prod` (`volume.nocopy: true` на 14 `<id>_storage`, `SIGQUIT` для 14 `*-http` и `SIGTERM` для 12 `*-worker` + 11 `*-scheduler`), но не перегенерировала корневые `compose.prod.yaml` и `compose.prod.files.yaml`.
- `T14` добавила 5 PHPStan 2.3 Collectors и `ExportAstFactsRule`, но не прогоняла сводный проход генерации и верификации `ast-facts` по всем 14 сервисам.
- `T15` добавила миграцию `ai.ai_consent_worker_leases` в `AiCore`.
- `T16` удалила `"edufy/contingent"` из `require` в `modules/school/SchoolOrg/composer.json` и добавила новые контракты/адаптеры, оставив `apps/school/composer.lock` и `architecture/generated/dependencies.json` устаревшими до барьера.

**Цель барьерной задачи `T17`:** убедиться, что все 8 предшествующих задач имеют `status === "done"`, свести и исполнить все накопленные `canonical_metadata_deltas` (обновить `apps/school/composer.lock`, регенерировать `GEN`-манифесты и `compose.prod.yaml` / `compose.prod.files.yaml`), выполнить первичный прогон верификации `ast-facts` по всем 14 сервисам, и подтвердить чистоту всей системы гейтами `workspace check`, `contracts check`, `compose-prod-hardening.sh`, `db-clean-install.sh` и затронутыми scoped suites **без «тихих правок» бизнес-кода** за пределами `GEN`.

## 2. Предусловия и обязательное чтение

### Предусловия (строго fail-closed!)
Перед любыми действиями прочитать все 8 квитанций Wave 3 и убедиться, что у **каждой** `"status": "done"` и `exit_code === 0` по всем проверкам:
- `plan/core-ench/evidence/T09.json`
- `plan/core-ench/evidence/T10.json`
- `plan/core-ench/evidence/T11.json`
- `plan/core-ench/evidence/T12.json`
- `plan/core-ench/evidence/T13.json`
- `plan/core-ench/evidence/T14.json`
- `plan/core-ench/evidence/T15.json`
- `plan/core-ench/evidence/T16.json`

Если хотя бы одна квитанция отсутствует или имеет `status !== "done"`, барьер `T17` немедленно останавливается и записывает `status: "blocked"` в `plan/core-ench/evidence/T17.json` с указанием блокирующих ID.

### Обязательное чтение перед правками
- `plan/core-ench/specs/S00-execution-contract.md`: §2–§5 (правила барьерных задач, строгий запрет «тихо чинить» бизнес-код в барьере).
- Из `read_scope`:
  - `plan/core-ench/inventory/generated-files.json` (точный перечень всех 122 разрешённых `GEN`-файлов, включая 14 канонических `architecture/generated/ast-facts/<service>.json`).

## 3. Строгий `write_scope` и границы

Скопировано буквально из `plan/core-ench/write-scopes.json` (`scopes.T17`, `uses_gen_set: true`):

### Разрешено изменять (`modify` + `GEN`)
- `apps/school/composer.lock`
- Исключительно файлы из расширенного списка `plan/core-ench/inventory/generated-files.json` (ровно 122 пути: `AGENTS.md`, `CLAUDE.md`, 36 файлов `apps/<service>/bootstrap/catalog/{capabilities,data-ownership,modules}.json` для 12 owner-сервисов, 14 файлов `architecture/generated/ast-facts/<service>.json`, `architecture/generated/dependencies.json`, 21 файл `architecture/generated/modules/<Module>.json`, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, `compose.prod.yaml`, `compose.prod.files.yaml`, 22 файла `contracts/<owner>/{events/asyncapi,http/v1/openapi}.generated.json`, `docs/architecture/reference/module-map.md`, 21 файл `modules/<service>/<Module>/CONTEXT.md`).

### Разрешено создавать (`create`)
- *(все 14 канонических `architecture/generated/ast-facts/<service>.json` входят в `GEN` через `plan/core-ench/inventory/generated-files.json` и публикуются именно барьером `T17` с последующей регенерацией в барьерах `T25`, `T33`, `T41`, `T45`; живые логи и второй прогон проверки детерминизма пишутся в gitignored `storage/hybrid/modernization/T17/`.)*

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T17.json`

### Область чтения (`read_scope`)
- `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- Любой бизнес-код в `modules/`, `apps/` (кроме `apps/school/composer.lock` и `apps/<owner>/bootstrap/catalog/` из `plan/core-ench/inventory/generated-files.json`), `packages/`, `tools/`, `docker/` — **строго запрещено «тихо чинить» дефекты исходного кода внутри барьера `T17`** (`S00` §4 п.4)! При обнаружении ошибки в бизнес-коде или тестах зафиксировать `status: "blocked"` в `plan/core-ench/evidence/T17.json` с указанием задачи-владельца (`T09`..`T16`).
- `tools/composer.lock` (не обновлять; достаточно `composer -d tools dump-autoload`, обновляющего только gitignored `tools/vendor/autoload.php`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Проверить готовность Wave 3 и собрать матрицу `canonical_metadata_deltas`
Прочитать все 8 файлов `plan/core-ench/evidence/T09.json` .. `plan/core-ench/evidence/T16.json` и свести все `canonical_metadata_deltas`:

| Задача | Ожидаемые `canonical_metadata_deltas` | Действие в `T17` |
|---|---|---|
| `T09` | `resource_budgets_updated` (`student` BFF, `idle_in_transaction`) | Проверить через `php tools/bin/workspace check` и `tools/tests/db-role-timeouts.php`. |
| `T10` | `migrations_added` (9 файлов `2026_11_30_000300_expand_wire_fingerprints.php`) | Регенерировать `GEN` через `php tools/bin/workspace manifest --write`, прогнать `db-clean-install.sh` + `wire-fingerprint-schema.php`. |
| `T11` | `migration_and_console_command` (`jrn_homework_effects`, `journal:sweep-homework-effects`) | Регенерировать `GEN` через `workspace manifest --write`, проверить `Journal` integration и `db verify`. |
| `T12` | `migration_added` (`2026_11_30_000500_add_activation_custody.php`) | Регенерировать `GEN` через `workspace manifest --write`, проверить `Showcase` integration. |
| `T13` | `compose_prod_regenerate` (`volume.nocopy`, `SIGQUIT`/`SIGTERM`) | Выполнить `php tools/bin/compose-prod --write` и `php tools/bin/compose-prod --write --files`, затем `bash tools/tests/compose-prod-hardening.sh`. |
| `T14` | `ast_facts_initial_generation` (5 PHPStan Collectors + `ExportAstFactsRule`) | Выполнить `composer -d tools dump-autoload`, опубликовать 14 канонических файлов `architecture/generated/ast-facts/<service>.json` (входят в `GEN`!), проверить `coverage.status === "complete"` и побайтовый детерминизм через повторный прогон в `storage/hybrid/modernization/T17/ast-facts-run2/`. |
| `T15` | `migration_added` (`ai_consent_worker_leases`) | Регенерировать `GEN` через `workspace manifest --write`, проверить `AiCore` integration и `db verify`. |
| `T16` | `composer_and_dependency_graph` (удалён `edufy/contingent` из `SchoolOrg/composer.json` `require`) | Обновить `apps/school/composer.lock`, регенерировать `architecture/generated/dependencies.json` и `GEN` через `workspace manifest --write`, проверить `school-module-dag.php` и `workspace check` (правило `W9`). |

### Шаг 2. Обновить `apps/school/composer.lock` и автозагрузку `tools/`
1. Выполнить обновление lock-файла приложения `school` (вслед за правкой `modules/school/SchoolOrg/composer.json` из `T16`):
   ```bash
   composer -d apps/school update --lock --no-interaction
   ```
   Если в среде `apps/school/vendor` обновляется локально — убедиться через `git diff --name-only`, что из всех `composer.lock` изменился **только** `apps/school/composer.lock`!
2. Обновить автозагрузку инструментов (без правки `tools/composer.lock`):
   ```bash
   composer -d tools dump-autoload --no-interaction
   ```

### Шаг 3. Регенерировать все канонические `GEN`-файлы (Workspace + Compose Prod)
Выполнить строго в следующем порядке:
1. `php tools/bin/workspace manifest --write` — обновляет `architecture/generated/dependencies.json` (отражает разрыв цикла `SchoolOrg <-> Contingent`), `architecture/generated/modules/<Module>.json`, `architecture/manifests/modules.json`, `architecture/manifests/profiles.json`, 36 файлов `apps/<owner>/bootstrap/catalog/`, 21 `CONTEXT.md` и `docs/architecture/reference/module-map.md`.
2. `php tools/bin/compose-prod --write` — перегенерирует корневой `compose.prod.yaml` (`volume.nocopy: true` на 14 `<id>_storage`, `SIGQUIT` для 14 `*-http`, `SIGTERM` для 12 `*-worker` и 11 `*-scheduler`).
3. `php tools/bin/compose-prod --write --files` — перегенерирует корневой `compose.prod.files.yaml`.
4. Проверить `php tools/bin/contracts check` (если контракты требуют обновления generated OpenAPI/AsyncAPI файлов из `GEN` — сверить с `contracts check` и при необходимости переэкспортировать, затем снова проверить `contracts check`).

### Шаг 4. Опубликовать 14 канонических `architecture/generated/ast-facts/<service>.json` и проверить детерминизм
Создать каталог `architecture/generated/ast-facts/` и прогнать `tools/bin/isolation <service> --emit-ast-facts=architecture/generated/ast-facts/<service>.json` для всех 14 сервисов (`ai`, `commerce`, `community`, `content`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `public`, `school`, `admin`, `student`):
1. Для каждого из 14 сервисов убедиться, что `exit_code === 0`, JSON валиден (`schema_version === "edufy.ast-facts.v1"`), `coverage.status === "complete"`, `general_errors === []`, и в файле 0 путей `/vendor/edufy/` и 0 абсолютных путей.
2. Повторно прогнать `ai`, `school`, `student` во второй временный каталог `storage/hybrid/modernization/T17/ast-facts-run2/` и убедиться, что `sha256sum` каждого файла совпадает побайтово с `architecture/generated/ast-facts/<service>.json`.
3. Все 14 файлов `architecture/generated/ast-facts/<service>.json` входят в `plan/core-ench/inventory/generated-files.json` (122 `GEN`-пути) и далее поддерживаются актуальными в барьерах `T25`, `T33`, `T41`, `T45`.

### Шаг 5. Запустить интеграционные проверки Wave 3 и зафиксировать `plan/core-ench/evidence/T17.json`
1. Прогнать все системные проверки (`workspace check`, `contracts check`, `compose-prod-hardening.sh`, `school-module-dag.php`, `ast-facts.php`, `isolation-gate.php`, `db-clean-install.sh`, `db-role-timeouts.php`, `wire-fingerprint-schema.php`) и затронутые scoped suites (`Journal`, `Showcase`, `AiCore`, `SchoolOrg`, `Contingent`).
2. Если все проверки зелёные:
   - Проверить `php tools/bin/plan-check --verify-diff T17` (каждый изменённый файл обязан быть в `plan/core-ench/inventory/generated-files.json`, `apps/school/composer.lock` или `plan/core-ench/evidence/T17.json`).
   - Сформировать `plan/core-ench/evidence/T17.json` (`status: "done"`, полный список `modified_files`, `checks`, `reviewer_traps_verified`, `canonical_metadata_deltas: []` — все дельты Wave 3 закрыты!).
   - Проверить `php tools/bin/plan-check --verify-evidence T17`.
3. Если какая-либо проверка упала из-за бага бизнес-кода из `T09`..`T16`:
   - **НЕ править** исходный код вне `GEN`! Зафиксировать `status: "blocked"` в `plan/core-ench/evidence/T17.json` с точным логом и ID задачи-владельца.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняется без изменений:**
  - Ни один тест в репозитории не редактируется в барьерной задаче `T17` — все тесты Wave 3 (`T09`..`T16`) и платформенные гейты (`workspace check`, `contracts check`, `compose-prod-hardening.sh`, `db-clean-install.sh`, `isolation-gate.php`) выполняются как приёмочный интеграционный барьер.
- **Намеренно обновляется:**
  - Только сгенерированные артефакты из `plan/core-ench/inventory/generated-files.json` и `apps/school/composer.lock`.

## 6. Новые проверки и команды верификации

```bash
mkdir -p architecture/generated/ast-facts storage/hybrid/modernization/T17/ast-facts-run2

# 1. Обновление Composer lock и регенерация GEN
composer -d apps/school update --lock --no-interaction \
  2>&1 | tee storage/hybrid/modernization/T17/school-composer-lock.log

composer -d tools dump-autoload --no-interaction \
  2>&1 | tee storage/hybrid/modernization/T17/tools-dump-autoload.log

php tools/bin/workspace manifest --write \
  2>&1 | tee storage/hybrid/modernization/T17/workspace-manifest.log

php tools/bin/compose-prod --write \
  2>&1 | tee storage/hybrid/modernization/T17/compose-prod-write.log

php tools/bin/compose-prod --write --files \
  2>&1 | tee storage/hybrid/modernization/T17/compose-prod-files-write.log

# 2. Первичная генерация и проверка детерминизма ast-facts по всем 14 сервисам
for svc in ai commerce community content files government identity moderation notifications platform public school admin student; do
  php tools/bin/isolation "$svc" --emit-ast-facts="storage/hybrid/modernization/T17/ast-facts/${svc}.json"
done 2>&1 | tee storage/hybrid/modernization/T17/ast-facts-all14.log

for svc in ai school student; do
  php tools/bin/isolation "$svc" --emit-ast-facts="storage/hybrid/modernization/T17/ast-facts-run2/${svc}.json"
  cmp -s "storage/hybrid/modernization/T17/ast-facts/${svc}.json" "storage/hybrid/modernization/T17/ast-facts-run2/${svc}.json"
done 2>&1 | tee storage/hybrid/modernization/T17/ast-facts-determinism.log

# 3. Обязательные барьерные гейты и интеграционная регрессия Wave 3
php tools/bin/workspace check \
  2>&1 | tee storage/hybrid/modernization/T17/workspace-check.log

php tools/bin/contracts check \
  2>&1 | tee storage/hybrid/modernization/T17/contracts-check.log

bash tools/tests/compose-prod-hardening.sh \
  2>&1 | tee storage/hybrid/modernization/T17/compose-prod-hardening.log

bash tools/tests/db-clean-install.sh \
  2>&1 | tee storage/hybrid/modernization/T17/db-clean-install.log

php tools/tests/db-role-timeouts.php \
  2>&1 | tee storage/hybrid/modernization/T17/db-role-timeouts.log

php tools/tests/wire-fingerprint-schema.php \
  2>&1 | tee storage/hybrid/modernization/T17/wire-fingerprint-schema.log

php tools/tests/school-module-dag.php \
  2>&1 | tee storage/hybrid/modernization/T17/school-module-dag.log

php tools/tests/ast-facts.php \
  2>&1 | tee storage/hybrid/modernization/T17/ast-facts-test.log

php tools/tests/isolation-gate.php \
  2>&1 | tee storage/hybrid/modernization/T17/isolation-gate.log

# 4. Затронутые scoped suites Wave 3
tools/bin/suite school Journal integration \
  --filter='HomeworkTeacherDecisionJourneyTest|HomeworkWorkflowTest|HomeworkEffectRecoveryTest|AiAssessmentConfirmContourTest' \
  2>&1 | tee storage/hybrid/modernization/T17/suite-journal.log

tools/bin/suite public Showcase integration --filter=EnrollmentActivationContourTest \
  2>&1 | tee storage/hybrid/modernization/T17/suite-showcase.log

tools/bin/suite ai AiCore integration \
  --filter='ConsentWorkerRecoveryTest|ConsentCascadeDeliveryTest' \
  2>&1 | tee storage/hybrid/modernization/T17/suite-ai.log

tools/bin/suite school SchoolOrg integration \
  2>&1 | tee storage/hybrid/modernization/T17/suite-school-org.log

tools/bin/suite school Contingent integration \
  2>&1 | tee storage/hybrid/modernization/T17/suite-contingent.log

# 5. Валидация diff и квитанции барьера
php tools/bin/plan-check --verify-diff T17 \
  2>&1 | tee storage/hybrid/modernization/T17/plan-check-diff.log

php tools/bin/plan-check --verify-evidence T17 \
  2>&1 | tee storage/hybrid/modernization/T17/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit_code = 0`.
- `workspace-check.log` подтверждает отсутствие циклов зависимостей (вкл. `SchoolOrg <-> Contingent`) и чистоту правила `W9`.
- `compose-prod-hardening.log` проверяет обновлённые корневые `compose.prod.yaml` и `compose.prod.files.yaml` (`14 × nocopy`, `14 × SIGQUIT`, `23 × SIGTERM`).
- `ast-facts-all14.log` и `ast-facts-determinism.log` подтверждают `coverage.status === "complete"` для всех 14 сервисов и побайтовый детерминизм.
- `plan-check --verify-diff T17` и `--verify-evidence T17`: `exit 0`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Барьер `T17` синхронизирует исключительно производные манифесты (`GEN`), lock-файл `apps/school/composer.lock` и сгенерированные файлы `compose.prod.yaml` / `compose.prod.files.yaml` с уже проверенным исходным кодом Wave 3 (`T09`..`T16`).
  - Волна Wave 5 (`T18`..`T24`) может безопасно стартовать только после `status: "done"` в `plan/core-ench/evidence/T17.json`.
- **Безопасный откат:**
  - Откат `T17` сводится к `git checkout` затронутых файлов `GEN` и `apps/school/composer.lock` (исходный код Wave 3 при этом не затрагивается).

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `reviewer_traps_verified` файла `plan/core-ench/evidence/T17.json`:

- [ ] Проверены все 8 квитанций `plan/core-ench/evidence/T09.json` .. `plan/core-ench/evidence/T16.json` — у каждой `status === "done"`, и все их `canonical_metadata_deltas` обработаны.
- [ ] Барьер `T17` не вносил никаких «тихих исправлений» в бизнес-код или тесты — все изменённые файлы строго принадлежат множеству `plan/core-ench/inventory/generated-files.json ∪ {apps/school/composer.lock, plan/core-ench/evidence/T17.json}` (`plan-check --verify-diff T17` = `exit 0`).
- [ ] `apps/school/composer.lock` обновлён после удаления `edufy/contingent` из `SchoolOrg/composer.json` `require`, а `architecture/generated/dependencies.json` больше не содержит цикл `SchoolOrg <-> Contingent`.
- [ ] Корневые `compose.prod.yaml` и `compose.prod.files.yaml` перегенерированы командами `compose-prod --write` и `compose-prod --write --files` и проходят `bash tools/tests/compose-prod-hardening.sh`.
- [ ] Первичный прогон `ast-facts` выполнен для всех 14 сервисов в `storage/hybrid/modernization/T17/ast-facts/` с `coverage.status === "complete"` и побайтовым детерминизмом; лишних неотслеживаемых файлов в `architecture/generated/ast-facts/` нет.
- [ ] `php tools/bin/workspace check`, `php tools/bin/contracts check`, `bash tools/tests/db-clean-install.sh` и все 5 scoped suites Wave 3 завершились с `exit 0` и 0 skipped.
- [ ] `plan/core-ench/evidence/T17.json` валиден по `php tools/bin/plan-check --verify-evidence T17`.
