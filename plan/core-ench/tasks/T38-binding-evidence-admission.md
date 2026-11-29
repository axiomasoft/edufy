---
id: T38
slug: binding-evidence-admission
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S16]
audits: [DEV]
evidence: plan/core-ench/evidence/T38.json
log_dir: storage/hybrid/modernization/T38
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T38: Обязательное поле `binding_mode` (`live`/`double`/`mixed`/`unavailable`) в квитанциях `tools/bin/test`, `release-admit` и `release-acceptance.json`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` квитанции тестов и процедура допуска релиза не различают проверки на живых межсервисных рёбрах (`live`) и проверки на синтетических дублёрах (`double` / `Unavailable`), и не привязывают квитанции приёмки к ревизии релиза:

1. `tools/bin/test:600-668` (`retainJUnit()` и `finish()`): формирует итоговый JSON (`--out=<file>`) и `<out>.raw/receipt.json` **без** полей `binding_mode`, `synthetic_edges` и криптографической привязки `receipt_binding` (`git_commit`, `dirty_tree`, `input_digest_sha256`, `junit_sha256`, `derived_by`).
2. `tools/tests/release-acceptance.json:1-366`: ни один из сценариев контуров `01–08` не декларирует `required_binding_mode`, а в контуре `01` отсутствует live/mixed сценарий `tools/bin/dev-contour verify enrollment` (созданный в `T31`).
3. `tools/bin/release-admit:10-42,95-144`: допускает релизные образы только по меткам и `inventory`, не проверяя:
   - квитанцию приёмки `--acceptance-receipt=<file>` (на совпадение `git_commit` с `--expected-revision`, наличие `binding_mode`, достаточность `binding_mode` против `required_binding_mode`, отсутствие `skipped > 0` и `mixed` без `synthetic_edges`);
   - supply-chain attestations `--attestations-dir=<dir>` (подключая `tools/bin/lib/image-attestations.php` из `T37` при его наличии).
4. `tools/bin/lib/probe-results.php:1-116`: проверяет только JUnit-счётчики (`passed`/`failed`/`errors`/`skipped`), не предоставляя единого fail-closed валидатора таксономии `binding_mode` и `receipt_binding`.

**Цель задачи:** внедрить строгую 4-значную таксономию `binding_mode` (`live`, `double`, `mixed`, `unavailable`), автоматически выводимую runner-ом `tools/bin/test` (без слепого доверия вызывающему), добавить валидатор в `tools/bin/lib/probe-results.php`, обновить `tools/tests/release-acceptance.json` и `tools/bin/release-admit`, и покрыть все позитивные и негативные сценарии тестом `tools/tests/binding-evidence.php`.

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5.
- `plan/core-ench/specs/S16-dev-evidence-and-supply-chain.md` — §3 (Binding Evidence Admission: таксономия `binding_mode`, формат `tools/bin/test`, `release-acceptance.json`, `release-admit`) и §4 (чеклист ловушек ревьюера).
- Прочитать все файлы собственного `write_scope` перед правкой:
  - `tools/bin/test` (`L570-680` и места формирования `FAKE_DRIVERS` / `ownerBoundaryFixtures`),
  - `tools/bin/release-admit`,
  - `tools/bin/lib/probe-results.php`,
  - `tools/tests/release-acceptance.json`,
  - `tools/tests/release-acceptance-receipts.sh`,
  - `tools/tests/release-admit.sh`,
  - `tools/tests/test-runner.sh`.
- Проверить статус `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `tools/bin/test`
- `tools/bin/release-admit`
- `tools/bin/lib/probe-results.php`
- `tools/tests/release-acceptance.json`
- `tools/tests/release-acceptance-receipts.sh`
- `tools/tests/release-admit.sh`
- `tools/tests/test-runner.sh`

### Разрешено создать (`create`)
- `tools/tests/binding-evidence.php`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T38.json`

### Только для чтения (`read_scope`)
- (Дополнительных файлов вне `plan/core-ench/specs/S00-execution-contract.md`, `plan/core-ench/specs/S16-dev-evidence-and-supply-chain.md` и собственного `write_scope` не требуется.)

### Не трогать / Out-of-Scope
- **НЕ редактировать `tools/tests/release-acceptance.sh`** — этот файл **не входит** в `write_scope` `T38`! Существующий `release-acceptance.sh` корректно игнорирует дополнительные ключи в `release-acceptance.json` и JSON-квитанциях; вся строгая проверка `binding_mode` и `required_binding_mode` реализуется в `tools/bin/lib/probe-results.php` и `tools/bin/release-admit` и проверяется в `tools/tests/binding-evidence.php`, `tools/tests/release-acceptance-receipts.sh`, `tools/tests/release-admit.sh`.
- **НЕ редактировать `tools/bin/image` и `tools/bin/lib/image-attestations.php`** (принадлежат `T37` в этой же волне 9; в `release-admit` подключать `image-attestations.php` динамически через `is_file(__DIR__.'/lib/image-attestations.php')` при передаче `--attestations-dir`, чтобы `T38` мог выполняться и тестироваться независимо от порядка завершения `T37`!).
- **НЕ ломать dir-mount проверку в `tools/bin/release-admit`** (обновлённую под `compose.prod.files.yaml` в предыдущих волнах).
- **НЕ редактировать `GEN`-файлы** из `plan/core-ench/inventory/generated-files.json` и файлы других задач волны 9 (`T34`, `T35`, `T36`, `T37`, `T39`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Добавить единый fail-closed валидатор `binding_mode` в `tools/bin/lib/probe-results.php`
В пространстве имён `EdufyTools\Probe` сохранить без изменения существующие `runnerFiles()`, `green()`, `ledgerSections()` и добавить:

1. Константу `VALID_BINDING_MODES = ['live', 'double', 'mixed', 'unavailable']`.
2. **`validateBindingEvidence(array $receipt, ?string $requiredMode = null, array $requiredLiveEdges = [], ?string $expectedRevision = null): array`**
   - Проверяет:
     - наличие строкового `$receipt['binding_mode']` из `VALID_BINDING_MODES` (отсутствие или неизвестное значение → `throw new RuntimeException('binding-evidence: missing or invalid binding_mode')` — **никогда не трактуется как `live`!**);
     - `synthetic_edges` обязан присутствовать как `list<string>`:
       - если `binding_mode === 'mixed'` и `synthetic_edges === []` → **REJECT** (`RuntimeException`);
       - если `binding_mode === 'live'` и `synthetic_edges !== []` → **REJECT** (`RuntimeException`: нельзя заявлять `live` при непустых `synthetic_edges` / активных `FAKE_DRIVERS` или `ownerBoundaryFixtures`!);
     - иерархию достаточности (если передан `$requiredMode !== null`):
       - `required === 'live'` → допускается **только** `actual === 'live'`;
       - `required === 'mixed'` → допускается `actual === 'live'` или `actual === 'mixed'`; при наличии `$requiredLiveEdges` каждое ребро из `$requiredLiveEdges` обязано присутствовать в `$receipt['live_edges']` (если `actual === 'mixed'`);
       - `required === 'double'` → допускается `live`, `mixed` или `double`;
       - `required === 'unavailable'` → допускается **только** `actual === 'unavailable'`;
     - криптографическую привязку `receipt_binding` (если присутствует или если передан `$expectedRevision`):
       - при `$expectedRevision !== null`: `receipt_binding.git_commit` обязан быть 40-hex SHA и строго совпадать с `$expectedRevision` (несовпадение → **REJECT**);
       - `receipt_binding.input_digest_sha256` и `receipt_binding.junit_sha256` (при `status === 'passed'` и наличии JUnit) — валидные 64-hex SHA-256;
       - `skipped` обязан быть `0`, `failed === 0`, `errors === 0`, `status === 'passed'`.
   - Возвращает нормализованный отчёт `['binding_mode' => ..., 'synthetic_edges' => ..., 'live_edges' => ..., 'git_commit' => ...]`.
3. **`bindingModeSatisfies(string $actual, string $required): bool`** — чистая таблица достаточности из п. 2.
4. **`verifyAcceptanceReceipt(array $acceptanceReceipt, array $inventory, string $expectedRevision): array`**
   - Проверяет сводную квитанцию приёмки (формат `summary.json` из `release-acceptance.sh` + привязанные квитанции сценариев ИЛИ единый JSON с `scenarios[]` / `verdicts[]`):
     - `completed === true`, `failed === 0`, `exit_code === 0`, `head_sha === $expectedRevision` (или `git_commit === $expectedRevision`), и для каждого сценария из `$inventory['contours'][*]['scenarios']` проверяет наличие соответствующей квитанции, удовлетворяющей `required_binding_mode` и `required_live_edges` через `validateBindingEvidence()`.

### Шаг 2. Автоматический вывод `binding_mode` и `receipt_binding` в `tools/bin/test`
1. Добавить helper `deriveBindingEvidence(array $summary, array $envUsed, array $ownerFixtures, ?array $rawReceipt, string $storageRoot): array`:
   - Определяет `synthetic_edges` исключительно из реального runtime runner-а (НЕ из произвольного env вызывающего!):
     - Для `module --suite unit`: `synthetic_edges` включает `'no_database'` и все реально выставленные `FAKE_DRIVERS` (`'fake_drivers:'.implode(',', $fakeKeys)`).
     - Для `module --suite application|integration` и `service --suite component|boot`: добавляет `'fake_drivers:...'` (все применённые `FAKE_DRIVERS`) и `'owner_boundary_fixtures:'.implode(',', $ownerFixtures)` (все реально смонтированные фикстуры границ).
     - Для `package <pkg> --suite pgsql` (без `FAKE_DRIVERS` и без `ownerBoundaryFixtures`): `synthetic_edges = []`, `binding_mode = 'live'`.
   - Определяет `binding_mode`:
     - По умолчанию: если `$syntheticEdges !== []` → `'double'`; иначе → `'live'`.
     - Если внутри run storage (`$storageRoot.'/harness/binding-evidence.json'`) тест/фикстура явно записал валидный JSON с `"binding_mode": "unavailable"` (для тестов недоступных портов `*\Unavailable\*`) — принять `'unavailable'` (и записать в `synthetic_edges` маркер `'unavailable_ports'`).
     - **Fail-closed защита от подмены:** если в файле `binding-evidence.json` запрошен `'live'`, но `$syntheticEdges !== []` (есть `FAKE_DRIVERS` или `ownerBoundaryFixtures`) → игнорировать запрос и падать `refuse('test: cannot claim binding_mode=live while fake drivers or owner boundary fixtures are active')`!
   - Вычисляет `receipt_binding`:
     - `git_commit`: результат `git -C <root> rev-parse HEAD` (40-hex или `null`, если вне git-репозитория);
     - `dirty_tree`: bool по `git status --porcelain`;
     - `input_digest_sha256`: детерминированный SHA-256 от `json_encode(['kind', 'target', 'service', 'suite', 'filter', 'test_ids_sha256', 'binding_mode', 'synthetic_edges'])`;
     - `image_digest`: `getenv('EDUFY_IMAGE_DIGEST') ?: null`;
     - `junit_sha256`: `$rawReceipt['sha256'] ?? null`;
     - `derived_by`: `'tools/bin/test'`.
2. В `retainJUnit()` (`tools/bin/test:600-644`) и `finish()` (`tools/bin/test:646-668`):
   - Записывать `binding_mode`, `synthetic_edges`, `receipt_binding` в итоговый `$summary` (`--out=<file>`), а также продублировать `binding_mode` и `synthetic_edges` в `<out>.raw/receipt.json` (не нарушая ни одного существующего поля `run_id`, `child_exit`, `source`, `status`, `sha256`!).
   - Обновить `tools/tests/test-runner.sh` (`R1..R4`): в функции `raw()` дополнительно проверить, что итоговая квитанция содержит валидный `binding_mode` (`double` для `module Journal --suite unit` и `service school --suite boot`, `live` для `package testing --suite pgsql`), массив `synthetic_edges` и непустой `receipt_binding` с `junit_sha256 === $receipt['sha256']` и `derived_by === 'tools/bin/test'`.

### Шаг 3. Обновить `tools/tests/release-acceptance.json`
1. Для **каждого** сценария во всех контурах `01–08` добавить явное поле `"required_binding_mode"`:
   - для модульных/сервисных сценариев через `tools/bin/test ...` с дублёрами — `"double"` (а для сценариев, явно проверяющих `Unavailable`-границу — `"unavailable"` если тест помечает себя как `unavailable`, иначе `"double"`);
   - для live PG-сценариев (`k2-binding.sh`, `delivery-fence.sh`, `school-rls-policy.php` и аналогичных) — `"live"`.
2. В контур `"01"` добавить live/mixed сценарий `dev-contour` (созданный в `T31`):
   ```json
   {
     "scenario": "live public->school enrollment activation over HTTP Wire + K1 + E1",
     "selector": "dev-contour:enrollment",
     "path": "tools/bin/dev-contour",
     "disposition": "mapped",
     "required_binding_mode": "mixed",
     "required_live_edges": [
       "public->school:school.enrollment.activate"
     ],
     "command": "bash tools/bin/dev-contour verify enrollment --out={receipt}"
   }
   ```
   Убедиться, что `tools/tests/release-acceptance.json` остаётся валидным JSON и проходит синтаксическую загрузку в `tools/tests/release-acceptance.sh` (`load.php`).

### Шаг 4. Расширить `tools/bin/release-admit`
1. Подключить `require __DIR__.'/lib/probe-results.php';` в начале `tools/bin/release-admit`.
2. Добавить опциональные аргументы в режиме допуска (`admitRelease`, `L27-35`):
   - `--acceptance-receipt=<file>` — путь к сводной квитанции приёмки (плюс опциональный `--acceptance-inventory=<file>`, по умолчанию `tools/tests/release-acceptance.json`);
   - `--attestations-dir=<dir>` — путь к каталогу с OCI layouts или `attestations.json` по сервисам (`<dir>/<service>`).
   - Обновить `ADMISSION_USAGE` (`L10-15`) и `$optional` (`L30-32`).
3. При передаче `--acceptance-receipt=<file>`:
   - Прочитать квитанцию и инвентарь (`readJson`), вызвать `Probe\verifyAcceptanceReceipt($acceptanceReceipt, $inventory, $revision)`.
   - При любом нарушении (отсутствие `binding_mode`, `binding_mode` слабее `required_binding_mode`, `mixed` без `synthetic_edges`, `skipped > 0`, расхождение `git_commit`/`head_sha` с `--expected-revision`) — **fail-closed** с понятной диагностикой (до публикации `admitted.env` / `receipt.json`!).
   - Записать в итоговый `receipt.json` релиза секцию `'acceptance_evidence' => ['receipt_sha256' => ..., 'revision' => $revision, 'scenarios_verified' => ..., 'binding_modes' => ...]`.
4. При передаче `--attestations-dir=<dir>`:
   - Загрузить `tools/bin/lib/image-attestations.php` (fail-closed если отсутствует!).
   - Для каждого сервиса `$id` из `$images` проверить attestations (`verifyOciLayoutAttestations($attestationsDir.'/'.$id, $policy, $imageDigest)`), привязанные к `admitted digest` данного сервиса, и записать сводку в `$records[$id]['attestations']`.
5. **Сохранить 100% обратной совместимости:** все существующие вызовы `release-admit` без `--acceptance-receipt` и без `--attestations-dir` (в `tools/tests/release-admit.sh`) обязаны продолжать работать без поломок!

### Шаг 5. Обновить `tools/tests/release-acceptance-receipts.sh`, `tools/tests/release-admit.sh` и создать `tools/tests/binding-evidence.php`
1. В `tools/tests/release-acceptance-receipts.sh`:
   - В синтетической квитанции сценария (`L24`) добавить валидные `binding_mode: "double"`, `synthetic_edges: ["fake_drivers:all"]`, `receipt_binding`.
   - Добавить проверку через `tools/bin/lib/probe-results.php`, что сохранённые квитанции обоих сценариев проходят `validateBindingEvidence(..., 'double')`, а при требовании `'live'` — **отклоняются**!
2. В `tools/tests/release-admit.sh`:
   - Сохранить все существующие тесты admission / rollout / doctor / compose verification.
   - Добавить блок тестов для `--acceptance-receipt=<file>`:
     - позитив: валидная квитанция с `head_sha === CANDIDATE_REVISION` и достаточным `binding_mode` → `release-admit` проходит и записывает `acceptance_evidence` в `receipt.json`;
     - негатив #1: квитанция без `binding_mode` → `release-admit` падает (`exit != 0`);
     - негатив #2: квитанция с `binding_mode: "double"` против `required_binding_mode: "live"` → падает;
     - негатив #3: квитанция с `head_sha === PREVIOUS_REVISION` (не совпадает с `CANDIDATE_REVISION`) → падает;
     - негатив #4: квитанция с `binding_mode: "mixed"` и пустым `synthetic_edges: []` → падает.
3. Создать `tools/tests/binding-evidence.php`:
   - Автономный PHP-тест, напрямую проверяющий все инварианты `tools/bin/lib/probe-results.php` и схемы `tools/tests/release-acceptance.json`:
     1. Каждый сценарий в `tools/tests/release-acceptance.json` имеет валидный `required_binding_mode` ∈ `['live', 'double', 'mixed', 'unavailable']`; контур `01` содержит сценарий `dev-contour:enrollment` с `required_binding_mode === 'mixed'` и `required_live_edges`.
     2. Матрица `bindingModeSatisfies()`:
        - `live` удовлетворяет `live`, `mixed`, `double`, но НЕ `unavailable`;
        - `mixed` удовлетворяет `mixed`, `double`, но НЕ `live` и НЕ `unavailable`;
        - `double` удовлетворяет только `double` (НЕ `live`, НЕ `mixed`, НЕ `unavailable`);
        - `unavailable` удовлетворяет **только** `unavailable`.
     3. Все fail-closed негативы:
        - missing `binding_mode` → `RuntimeException`;
        - unknown `binding_mode: "hybrid"` → `RuntimeException`;
        - `binding_mode: "mixed"` с `synthetic_edges: []` → `RuntimeException`;
        - `binding_mode: "live"` с непустым `synthetic_edges: ["fake_drivers:AICORE_LLM_DRIVER"]` → `RuntimeException`;
        - `binding_mode: "double"` при `required: "live"` → `RuntimeException`;
        - `binding_mode: "mixed"` без обязательного `required_live_edges` → `RuntimeException`;
        - несовпадение `git_commit` с `expectedRevision` → `RuntimeException`;
        - `skipped: 1` при `status: "passed"` → `RuntimeException`.

### Шаг 6. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T38.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "release_admission_integration",
  "reason": "Integrated binding_mode evidence into tools/bin/test, release-acceptance.json, probe-results.php and release-admit (including --attestations-dir handoff from T37)",
  "commands": [
    "php tools/tests/binding-evidence.php",
    "bash tools/tests/release-admit.sh",
    "bash tools/tests/release-acceptance-receipts.sh"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - `tools/tests/release-admit.sh` (все существующие проверки digest, `composer.lock`, inventory, bundle locking, `verifyProductionCompose`).
  - `tools/tests/release-acceptance-receipts.sh` (изоляция raw-квитанций между сценариями).
  - `tools/tests/test-runner.sh` (`N1..N12b`, `P0..P4`, `R1..R5`).
- **Намеренно дополняются:**
  - `tools/tests/release-acceptance.json`: добавлены `required_binding_mode` во все сценарии и `dev-contour:enrollment` в контур `01`.
  - `tools/tests/release-acceptance-receipts.sh`, `tools/tests/release-admit.sh`, `tools/tests/test-runner.sh`: дополнены проверками `binding_mode`, `synthetic_edges`, `receipt_binding` и негативных отказов.
  - Новый тест `tools/tests/binding-evidence.php`.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T38` и выполнить:

```bash
# 1. Тест таксономии и негативов binding_mode (из execution.json)
php tools/tests/binding-evidence.php 2>&1 | tee storage/hybrid/modernization/T38/binding-evidence.log

# 2. Тест release-admit (из execution.json)
bash tools/tests/release-admit.sh 2>&1 | tee storage/hybrid/modernization/T38/release-admit.log

# 3. Тест release-acceptance-receipts (из execution.json)
bash tools/tests/release-acceptance-receipts.sh 2>&1 | tee storage/hybrid/modernization/T38/release-acceptance-receipts.log

# 4. Проверка квитанции реального запуска tools/bin/test (unit suite)
TEST_RUN_ID=t38_probe php tools/bin/test module Journal --suite unit --out=storage/hybrid/modernization/T38/journal-unit-receipt.json 2>&1 | tee storage/hybrid/modernization/T38/journal-unit.log
php -r 'require "tools/bin/lib/probe-results.php"; $r = json_decode(file_get_contents("storage/hybrid/modernization/T38/journal-unit-receipt.json"), true, flags: JSON_THROW_ON_ERROR); EdufyTools\Probe\validateBindingEvidence($r, "double"); echo "receipt binding_mode=".$r["binding_mode"]." OK\n";' 2>&1 | tee storage/hybrid/modernization/T38/journal-receipt-verify.log

# 5. Проверка test-runner.sh (в tools/db контейнере)
TEST_RUN_ID=t38_runner docker compose -f docker/compose.tools.yaml -p edufy-t38-runner --profile db run --rm --entrypoint bash test tools/tests/test-runner.sh 2>&1 | tee storage/hybrid/modernization/T38/test-runner.log

# 6. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T38 2>&1 | tee storage/hybrid/modernization/T38/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T38 2>&1 | tee storage/hybrid/modernization/T38/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- Квитанция `journal-unit-receipt.json` содержит `"binding_mode": "double"`, непустой `"synthetic_edges"` и `"receipt_binding"` с `git_commit`, `input_digest_sha256`, `junit_sha256`, `"derived_by": "tools/bin/test"`.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Добавление `binding_mode`, `synthetic_edges`, `receipt_binding` в квитанции `tools/bin/test` строго аддитивно; существующие парсеры (`release-acceptance.sh`, `probe-results.php::runnerFiles()`) продолжают работать.
  - Флаги `--acceptance-receipt` и `--attestations-dir` в `release-admit` опциональны для обратной совместимости существующих вызовов, но fail-closed при передаче.
- **Безопасный откат:**
  - `git checkout` 7 модифицированных файлов + удаление `tools/tests/binding-evidence.php`.

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T38.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] `binding_mode` в `tools/bin/test` выводится самим runner-ом из реальных `FAKE_DRIVERS` / `ownerBoundaryFixtures` — попытка заявить `live` при активных фейках или фикстурах падает fail-closed.
- [ ] Отсутствие `binding_mode` в квитанции **всегда** отклоняется (никогда не трактуется по умолчанию как `live`).
- [ ] `binding_mode === "mixed"` с пустым `synthetic_edges: []` отклоняется fail-closed.
- [ ] `binding_mode === "unavailable"` удовлетворяет **только** требование `unavailable` (и наоборот — `live`/`double` не удовлетворяют `unavailable`).
- [ ] `release-admit --acceptance-receipt` сверяет `git_commit`/`head_sha` квитанции с `--expected-revision` и отклоняет `skipped > 0`.
- [ ] `tools/tests/release-acceptance.sh` и `tools/bin/image` **не тронуты** (строго вне `write_scope` `T38`).
- [ ] В `tools/tests/release-acceptance.json` каждый сценарий имеет валидный `required_binding_mode`, а в контуре `01` присутствует сценарий `dev-contour:enrollment`.
