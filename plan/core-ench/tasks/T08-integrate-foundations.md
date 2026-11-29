---
id: T08
slug: integrate-foundations
wave: 2
kind: barrier
depends_on: [T02, T03, T04, T05, T06, T07]
specs: [S00]
audits: [DB, WIRE, OUT, OPS, FILES, CTX]
evidence: plan/core-ench/evidence/T08.json
log_dir: storage/hybrid/modernization/T08
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T08: Интеграционный барьер Wave 1: регенерация `GEN`, manifests, contracts и scoped suites

## 1. Цель и наблюдаемый дефект

Задачи Wave 1 (`T02`, `T03`, `T04`, `T05`, `T06`, `T07`) исполнялись строго изолированно и по контракту `S00` §2–§4 **не имели права модифицировать `GEN`-файлы** из `plan/core-ench/inventory/generated-files.json`. В результате после завершения Wave 1 в рабочем дереве накоплены следующие ожидаемые метаданные-дельты (`canonical_metadata_deltas`):

- от `T02`: 5 новых upgrade-миграций с уникальными basename (`AiCore`, `Government`, `SchoolOrg`, `Contingent`, `Journal`) и `V7` `pg_proc` gate в `tools/bin/db`;
- от `T03`: новый код ошибки `command_in_progress` в `contracts/_shared/errors.json` и `contracts/_shared/error.schema.json`, требующий перепроверки `php tools/bin/contracts check` и возможной регенерации экспортируемых контрактов;
- от `T04`: новая миграция `packages/outbox/database/migrations/2026_11_30_000200_add_intent_claim_leases.php`;
- от `T07`: исправленная логика `resolveModuleOwnedTables()` в `tools/bin/lib/workspace.php` и нормализованные 1 609 путей в `architecture/manifests/data-ownership.json`, требующие перегенерации карточек модулей (`architecture/generated/modules/Journal.json` и остальных 20 модулей, чтобы `jrn_marks` и все 21 модулей попали в `owns_tables`), сервис-каталогов (`apps/<service>/bootstrap/catalog/data-ownership.json`) и паспортов `CONTEXT.md`.

Цель интеграционного барьера `T08` — проверить квитанции `T02..T07`, выполнить все накопленные генераторы `GEN`, подтвердить целостность графа/контрактов (`workspace check`, `contracts check`) и прогнать кросс-модульные scoped suites Wave 1 до разблокировки Wave 3 (`T09..T16`).

## 2. Предусловия и обязательное чтение

Предусловия: `depends_on: [T02, T03, T04, T05, T06, T07]`.
**Жёсткое предусловие барьера:** все 6 квитанций `plan/core-ench/evidence/T02.json` .. `plan/core-ench/evidence/T07.json` обязаны существовать, проходить `php tools/bin/plan-check --verify-evidence TXX` с `exit 0` и иметь `"status": "done"`.

Обязательно прочитать перед началом выполнения:
1. `plan/core-ench/specs/S00-execution-contract.md`:
   - `§2` (`L24-78`) — формат квитанции и `canonical_metadata_deltas`;
   - `§3` (`L79-141`) — `plan-check --verify-evidence` и `--verify-diff`;
   - `§4` (`L143-149`) — строгие правила барьерных задач (включая запрет «тихо чинить» баги бизнес-кода за пределами `GEN`!).
2. `read_scope` задачи (из `plan/core-ench/write-scopes.json`):
   - `plan/core-ench/inventory/generated-files.json`
3. Квитанции завершённой Wave 1:
   - `plan/core-ench/evidence/T02.json`
   - `plan/core-ench/evidence/T03.json`
   - `plan/core-ench/evidence/T04.json`
   - `plan/core-ench/evidence/T05.json`
   - `plan/core-ench/evidence/T06.json`
   - `plan/core-ench/evidence/T07.json`

## 3. Строгий `write_scope` и границы

Точные пути из `plan/core-ench/write-scopes.json` (`uses_gen_set: true`):

- **`modify`:** `[]` (пусто; модификация разрешена **исключительно** для 108 файлов, явно перечисленных в `plan/core-ench/inventory/generated-files.json`)
- **`create`:** `[]`
- **`evidence`:**
  - `plan/core-ench/evidence/T08.json`
- **`read_scope`:**
  - `plan/core-ench/inventory/generated-files.json`

### Не трогать / Out-of-Scope
- **КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО** редактировать любой исходный файл бизнес-кода, миграций, тестов, конфигов или инструментов (каталоги `modules/`, `packages/`, `apps/`, `tools/bin/`, `contracts/_shared/`, `architecture/manifests/data-ownership.json`)!
- Если при выполнении `workspace check`, `contracts check` или scoped suites обнаруживается дефект в исходном коде одной из задач `T02..T07`, барьер `T08` **НЕ имеет права** «тихо чинить» его — барьер обязан остановиться, зафиксировать `"status": "blocked"` в `plan/core-ench/evidence/T08.json` с точным указанием проблемной задачи-владельца (`T02..T07`), команды, лога и строки ошибки.
- Не трогать файлы `compose.prod.yaml` / `compose.prod.files.yaml` / `AGENTS.md` / `CLAUDE.md`, если их исходные генераторы не менялись в Wave 1 (и проверить, что `git diff` в `T08` содержит только реально затронутые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`).

## 4. Пошаговая инструкция реализации

### Шаг 1. Верифицировать квитанции Wave 1 (`T02..T07`) и собрать `canonical_metadata_deltas`
1. Прогнать `php tools/bin/plan-check --verify-evidence <ID>` для каждой из 6 задач `T02`, `T03`, `T04`, `T05`, `T06`, `T07`.
2. Убедиться, что у каждой задачи в `plan/core-ench/evidence/<ID>.json` значение `"status"` равно `"done"`. Если хотя бы одна задача `"blocked"` или не прошла `--verify-evidence` — немедленно остановить `T08` со статусом `"blocked"`.
3. Собрать все записи `canonical_metadata_deltas` с `"target_barrier": "T08"` из `plan/core-ench/evidence/T02.json` .. `T07.json` и убедиться, что все указанные в них команды покрыты Шагами 2–4 ниже.

### Шаг 2. Выполнить регенерацию `GEN`-артефактов Wave 1
1. Запустить генератор манифестов и карточек модулей:
   ```bash
   php tools/bin/workspace manifest --write \
     2>&1 | tee storage/hybrid/modernization/T08/workspace-manifest-write.log
   ```
2. Если `php tools/bin/contracts check` потребует обновления экспортируемых OpenAPI/AsyncAPI-файлов из `plan/core-ench/inventory/generated-files.json` (`contracts/<owner>/http/v1/openapi.generated.json`, `contracts/<owner>/events/asyncapi.generated.json`), выполнить официальную команду регенерации контрактов (`php tools/bin/contracts export` / `--write`, сверившись с `php tools/bin/contracts --help`), предварительно убедившись, что она изменяет **только** файлы из `plan/core-ench/inventory/generated-files.json`.
3. Проверить точечно ключевой результат `T07` после регенерации:
   - в `architecture/generated/modules/Journal.json` поле `owns_tables` теперь содержит `"jrn_marks"` (и все остальные `jrn_*` таблицы из `data-ownership.json`);
   - во всех `apps/<service>/bootstrap/catalog/data-ownership.json` (12 owner-сервисов) ровно `0` вхождений `Modules/`.

### Шаг 3. Прогнать интеграционные проверки контрактов и workspace
1. `php tools/bin/workspace check` → `exit 0`.
2. `php tools/bin/contracts check` → `exit 0`.
3. Проверить генерацию контекстного пакета: `php tools/bin/context-pack Journal` (если создаёт локальные gitignored файлы в `.context/Journal/`, убедиться, что `.context/Journal/owned-tables.json` содержит `"jrn_marks"`, и не оставлять untracked-мусора вне `.context/`).

### Шаг 4. Прогнать интегрированные scoped suites и smoke-проверки затронутых контуров Wave 1
Запустить ключевые проверки всех 6 направлений Wave 1 поверх обновлённых `GEN`-артефактов (логи строго в `storage/hybrid/modernization/T08/`):
1. DB (`T02`): `php tools/tests/db-function-security.php`
2. Wire (`T03`): `php tools/tests/wire-command-contention.php`, `tools/bin/suite commerce Billing integration --filter=WireDurabilityTest`, `tools/bin/suite ai AiCore integration --filter=RunRequestWireTest`, `tools/bin/suite government Government integration --filter=ReviewerPreparationOwnerTest`, `tools/bin/suite school Contingent integration --filter=ConcurrentEnrollmentTest`
3. Outbox (`T04`): `php tools/tests/intent-worker-recovery.php`, `bash tools/tests/delivery-fence.sh`
4. Student BFF (`T05`): `php tools/bin/test service student --suite component`
5. Files (`T06`): `tools/bin/suite files Files unit`, `tools/bin/suite files Files integration --filter='FileLifecycleTest|CanonicalBytePurgeTest'`
6. Context/Ownership (`T07`): `php tools/tests/ownership-context-coverage.php`, `php tools/tests/workspace-context.php`

### Шаг 5. Проверить строгость `write_scope` барьера и записать `plan/core-ench/evidence/T08.json`
1. Убедиться, что `git status --porcelain` содержит **только** файлы из `plan/core-ench/inventory/generated-files.json` и `plan/core-ench/evidence/T08.json`.
2. Сформировать `plan/core-ench/evidence/T08.json` со списком всех фактически обновлённых `GEN`-файлов в `modified_files`, `"canonical_metadata_deltas": []` (все дельты Wave 1 погашены в `T08`), всеми `checks` и заполненным `reviewer_traps_verified`.
3. Выполнить `php tools/bin/plan-check --verify-evidence T08` и `php tools/bin/plan-check --verify-diff T08`.

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без изменений:** все тестовые файлы репозитория (барьерная задача `T08` не редактирует ни одного теста).
- **Намеренно перегенерируются:** только затронутые `GEN`-файлы из `plan/core-ench/inventory/generated-files.json` (в первую очередь `architecture/generated/modules/*.json`, `apps/*/bootstrap/catalog/data-ownership.json`, `architecture/generated/dependencies.json`, `modules/*/*/CONTEXT.md`, `contracts/*/http/v1/openapi.generated.json` при наличии изменений схемы ошибок).

## 6. Новые проверки и команды верификации

```bash
mkdir -p storage/hybrid/modernization/T08

for tid in T02 T03 T04 T05 T06 T07; do
  php tools/bin/plan-check --verify-evidence "$tid" \
    2>&1 | tee "storage/hybrid/modernization/T08/precheck-${tid}.log"
done

php tools/bin/workspace manifest --write \
  2>&1 | tee storage/hybrid/modernization/T08/workspace-manifest-write.log

php tools/bin/workspace check \
  2>&1 | tee storage/hybrid/modernization/T08/workspace-check.log

php tools/bin/contracts check \
  2>&1 | tee storage/hybrid/modernization/T08/contracts-check.log

php tools/tests/ownership-context-coverage.php \
  2>&1 | tee storage/hybrid/modernization/T08/ownership-context-coverage.log

php tools/tests/db-function-security.php \
  2>&1 | tee storage/hybrid/modernization/T08/db-function-security.log

php tools/tests/wire-command-contention.php \
  2>&1 | tee storage/hybrid/modernization/T08/wire-command-contention.log

php tools/tests/intent-worker-recovery.php \
  2>&1 | tee storage/hybrid/modernization/T08/intent-worker-recovery.log

php tools/bin/test service student --suite component \
  2>&1 | tee storage/hybrid/modernization/T08/student-component.log

tools/bin/suite files Files integration --filter='FileLifecycleTest|CanonicalBytePurgeTest' \
  2>&1 | tee storage/hybrid/modernization/T08/files-integration.log

php tools/bin/plan-check --verify-evidence T08 \
  2>&1 | tee storage/hybrid/modernization/T08/verify-evidence.log

php tools/bin/plan-check --verify-diff T08 \
  2>&1 | tee storage/hybrid/modernization/T08/verify-diff.log
```

Ожидаемые результаты:
- Все команды завершаются с `exit_code = 0`.
- `architecture/generated/modules/Journal.json` содержит `"jrn_marks"` в `owns_tables`.
- `apps/<service>/bootstrap/catalog/data-ownership.json` (для всех 12 owner-сервисов) содержат `0` путей `Modules/`.
- `plan-check --verify-diff T08` подтверждает, что изменённые файлы строго принадлежат множеству `plan/core-ench/inventory/generated-files.json` ∪ `{plan/core-ench/evidence/T08.json}`.

## 7. Совместимость и безопасный откат

- `T08` изменяет только производные (генерируемые) файлы, полностью восстановимые повторным запуском `php tools/bin/workspace manifest --write` и `git checkout -- <GEN-files>`.
- После прохождения `T08` открывается параллельное исполнение Wave 3 (`T09..T16`) поверх согласованных манифестов и каталогов.

## 8. Ловушки ревьюера

Каждый пункт обязан быть проверен и отражён в `plan/core-ench/evidence/T08.json` (`reviewer_traps_verified`):

- [ ] Все 6 квитанций `plan/core-ench/evidence/T02.json` .. `T07.json` проверены через `plan-check --verify-evidence` и имеют `status === "done"`.
- [ ] Все накопленные `canonical_metadata_deltas` с `target_barrier === "T08"` обработаны; в `plan/core-ench/evidence/T08.json` поле `canonical_metadata_deltas` пусто (`[]`).
- [ ] `architecture/generated/modules/Journal.json` содержит `"jrn_marks"` в `owns_tables`, а 12 каталогов `apps/*/bootstrap/catalog/data-ownership.json` содержат `0` путей `Modules/`.
- [ ] `php tools/bin/workspace check` и `php tools/bin/contracts check` оба прошли с `exit 0`.
- [ ] В `T08` не было внесено ни одной ручной правки в исходный код бизнес-модулей, пакетов, миграций или тестов за пределами `plan/core-ench/inventory/generated-files.json` (подтверждено `php tools/bin/plan-check --verify-diff T08`).
- [ ] Все логи проверок записаны в `storage/hybrid/modernization/T08/`, ни одна проверка не помечена как `skipped`/`not-run`.
