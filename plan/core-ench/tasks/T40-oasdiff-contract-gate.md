---
id: T40
slug: oasdiff-contract-gate
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S13]
audits: [BOUND, DEV]
evidence: plan/core-ench/evidence/T40.json
log_dir: storage/hybrid/modernization/T40
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T40: Блокирующий `oasdiff` N/N-1 breaking-change gate в `tools/bin/gate` и CI (`.github/workflows/tests.yml`)

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` проверка N/N-1 обратной совместимости HTTP-контрактов опирается только на внутренний `tools/bin/contracts compat` и не запускает независимый OpenAPI 3.1 breaking-change анализатор:

1. `tools/bin/gate:260-267`: функция `contracts()` распаковывает `$base` в `storage/hybrid/gate/$RUN/contracts-base` и запускает `contracts check`, `contracts export --check`, `contracts compat --base-dir="$nb"`, но **не** запускает `oasdiff breaking` по 12 файлам `contracts/<owner>/http/v1/openapi.generated.json`.
2. `.github/workflows/tests.yml:387-469`: job `contracts` проверяет `contracts compat --base-dir=storage/hybrid/ci/contracts-base` (`L452-453`), но не имеет кэшированного SHA-256-пиннинга `oasdiff` и блокирующего шага `oasdiff-check.sh`.
3. `tools/tests/ci-negatives.sh:102-109,217-247`: проверяет `contracts compat` и `ci-gate.php`, но не проверяет, что `oasdiff-check.sh` реально подключён в `.github/workflows/tests.yml` как блокирующий шаг (без `continue-on-error: true`).
4. Нет пиннинга инструмента `architecture/manifests/oasdiff-tool.json` с проверенными SHA-256 checksums архивов (`linux_amd64`, `linux_arm64`), из-за чего невозможна воспроизводимая и безопасная загрузка без `curl | sh` / `:latest`.

**Цель задачи:** закрепить точную версию и проверенные SHA-256 архивов `oasdiff` в `architecture/manifests/oasdiff-tool.json`, реализовать fail-closed обёртку `tools/bin/lib/oasdiff-check.sh`, встроить её в `tools/bin/gate` и `.github/workflows/tests.yml` (внутри обязательного job `contracts`, с корректным `merge-base`), обновить `tools/tests/ci-negatives.sh` / `tools/tests/ci-gate.php` и доказать работу позитивными и негативными тестами в `tools/tests/oasdiff-gate.sh`.

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5.
- `plan/core-ench/specs/S13-module-boundaries-and-static-gates.md` — Часть III (§3.1–§3.4: `oasdiff-tool.json`, `oasdiff-check.sh`, `merge-base`, интеграция в `tools/bin/gate` и `.github/workflows/tests.yml`, `oasdiff-gate.sh`) и чеклист `T40`.
- `read_scope`:
  - `tools/bin/contracts` (понять структуру `contracts/<owner>/http/v1/openapi.generated.json` и формат `contracts compat`).
- Прочитать файлы собственного `write_scope` (`.github/workflows/tests.yml` секции `impact` и `contracts`, `tools/bin/gate:260-268`, `tools/tests/ci-gate.php`, `tools/tests/ci-negatives.sh`) и проверить статус `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `.github/workflows/tests.yml`
- `tools/bin/gate`
- `tools/tests/ci-gate.php`
- `tools/tests/ci-negatives.sh`

### Разрешено создать (`create`)
- `tools/bin/lib/oasdiff-check.sh`
- `architecture/manifests/oasdiff-tool.json`
- `tools/tests/oasdiff-gate.sh`

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T40.json`

### Только для чтения (`read_scope`)
- `tools/bin/contracts`

### Не трогать / Out-of-Scope
- **НЕ редактировать `tools/bin/contracts`** (`read_scope`).
- **НЕ редактировать файлы `contracts/<owner>/http/v1/openapi.generated.json`** — это `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`! Все позитивные/негативные мутации OpenAPI в `tools/tests/oasdiff-gate.sh` выполняются строго во временных копиях (`mktemp -d`).
- **НЕ добавлять новый job в `.github/workflows/tests.yml` без синхронизации `tools/tests/ci-gate.php`** — `oasdiff-check.sh` встраивается шагом в существующий обязательный job `contracts` (`ci-gate.php` проверяет точное совпадение `REQUIRED == jobs == ci-gate.needs`!).
- **НЕ редактировать** файлы других задач волны 9 (`T34`, `T35`, `T36`, `T37`, `T38`, `T39`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `architecture/manifests/oasdiff-tool.json` с реальными проверенными SHA-256
1. Скачать официальный `checksums.txt` релиза `oasdiff` (например `v1.11.7` или актуального стабильного релиза `oasdiff/oasdiff` с GitHub Releases) и верифицировать реальные 64-hex `sha256` для `linux_amd64` и `linux_arm64` (проверить `sha256sum` скачанного архива локальной архитектуры и совпадение с `checksums.txt`!).
2. Записать `architecture/manifests/oasdiff-tool.json` **без каких-либо placeholder-строк**:
   ```json
   {
     "schema_version": 1,
     "tool": "oasdiff",
     "version": "1.11.7",
     "release_url_template": "https://github.com/oasdiff/oasdiff/releases/download/v{version}/oasdiff_{version}_{os}_{arch}.tar.gz",
     "archives": {
       "linux_amd64": {
         "filename": "oasdiff_1.11.7_linux_amd64.tar.gz",
         "sha256": "<REAL_64_HEX_FROM_OFFICIAL_CHECKSUMS>"
       },
       "linux_arm64": {
         "filename": "oasdiff_1.11.7_linux_arm64.tar.gz",
         "sha256": "<REAL_64_HEX_FROM_OFFICIAL_CHECKSUMS>"
       }
     }
   }
   ```
   - Запрещены `:latest`, `curl | sh`, пустые или placeholder-хеши!

### Шаг 2. Создать `tools/bin/lib/oasdiff-check.sh` (`chmod +x`)
Реализовать fail-closed Bash-скрипт с сигнатурой:
```bash
bash tools/bin/lib/oasdiff-check.sh --base-dir=<base_contracts_dir> [--head-dir=contracts] [--bin=<path_to_oasdiff>] [--manifest=<path_to_manifest>]
```

Обязательные инварианты поведения:
1. **Разбор и проверка манифеста (`architecture/manifests/oasdiff-tool.json` по умолчанию, переопределяемый через `--manifest=` для негативного теста checksum):**
   - Валидирует JSON, наличие `version`, `release_url_template`, `archives.<os>_<arch>.filename` и строго 64-hex `archives.<os>_<arch>.sha256`.
   - Определяет архитектуру хоста (`uname -s` → `linux`, `uname -m`: `x86_64` → `amd64`, `aarch64|arm64` → `arm64`).
2. **Поиск/загрузка бинарника с обязательной проверкой SHA-256 (fail-closed):**
   - Если передан `--bin=<path>` или env `EDUFY_OASDIFF_BIN`: проверить `test -x`, иначе `exit 1`.
   - Иначе проверить кэш `storage/hybrid/tools/bin/oasdiff-<version>` (и sidecar `.sha256` маркер, соответствующий `manifest.archives[platform].sha256`! Если манифест изменил `sha256`, а sidecar не совпадает — кэш считается невалидным и перепроверяется/перезагружается!).
   - Если кэша нет: скачать архив во временный файл (если задана env `EDUFY_OASDIFF_ARCHIVE_URL` — для локальных offline-тестов — использовать `file://` или URL из env, иначе подставить `{version}`, `{os}`, `{arch}` в `release_url_template`), **вычислить `sha256sum` и сравнить с `expected_sha256`**. При малейшем несовпадении немедленно удалить архив, вывести `"oasdiff-check: SHA-256 mismatch for ..."` в STDERR и выйти с **`exit 1`**!
   - Распаковать бинарник `oasdiff` во временный каталог, атомарно переместить в `storage/hybrid/tools/bin/oasdiff-<version>`, записать `.sha256` sidecar.
   - Если скачать/найти бинарник не удалось (например offline без кэша) → **fail-closed `exit 1`** (никогда не делать `exit 0` / silent skip!).
3. **Обход всех OpenAPI-контрактов (`<base-dir>/*/http/v1/openapi.generated.json` и `<head-dir>/*/http/v1/openapi.generated.json`):**
   - Если `<base-dir>` пуст (первичная ветка без base contracts) — проверить, что в `<head-dir>` все `openapi.generated.json` валидны (`"$oasdiff_bin" breaking "$head_spec" "$head_spec"`), вывести явное сообщение и выйти `0` (или если `--require-base` — `exit 1`).
   - Для каждого `<owner>` из `<base-dir>/*/http/v1/openapi.generated.json`:
     - Проверить наличие `<head-dir>/<owner>/http/v1/openapi.generated.json`: если файл удалён → **FAIL (`exit 1`)** с сообщением `"oasdiff-check: FAIL <owner>: openapi.generated.json removed (breaking change)"`!
     - Если `cmp -s "$base_spec" "$head_spec"` → быстрый pass (`"oasdiff-check: PASS <owner> (unchanged)"`), без траты времени на `oasdiff`.
     - Иначе выполнить:
       ```bash
       "$oasdiff_bin" breaking "$base_spec" "$head_spec" --fail-on ERR --format text
       ```
     - При ненулевом коде возврата → напечатать отчёт с именем `<owner>` и увеличить счётчик ошибок (в конце `exit 1`).
   - Для каждого нового `<owner>`, появившегося только в `<head-dir>` (отсутствующего в `<base-dir>`): прогнать `"$oasdiff_bin" breaking "$head_spec" "$head_spec" --fail-on ERR --format text` для проверки валидности OpenAPI 3.1 документа.
   - В конце напечатать сводку `oasdiff-check: OK (checked=<N>, changed=<M>)` и выйти `0` только при `0` ошибок.

### Шаг 3. Подключить `oasdiff-check.sh` в `tools/bin/gate`
В `tools/bin/gate:260-266`, внутри функции `contracts()`:
- `$base` уже является `merge-base`, а `$nb` (`storage/hybrid/gate/$RUN/contracts-base`) уже содержит распакованные базовые контракты.
- Добавить блокирующий вызов сразу после `contracts compat --base-dir="$nb"`:
  ```bash
  contracts() {
    local nb="storage/hybrid/gate/$RUN/contracts-base"; mkdir -p "$nb"
    if git cat-file -e "$base:contracts/_shared" 2>/dev/null; then git archive "$base" contracts | tar -x -C "$nb" --strip-components=1; fi
    tools --entrypoint php tools tools/bin/contracts check \
      && tools --entrypoint php tools tools/bin/contracts export --check \
      && tools --entrypoint php tools tools/bin/contracts compat --base-dir="$nb" \
      && bash tools/bin/lib/oasdiff-check.sh --base-dir="$nb" --head-dir=contracts
  }
  ```
- Примечание: запускать `oasdiff-check.sh` с учётом окружения (на хосте или внутри `tools` — убедиться, что `storage/hybrid/tools/bin` доступен и `bash tools/bin/lib/oasdiff-check.sh` работает одинаково стабильно как из `gate`, так и из CI).

### Шаг 4. Подключить `oasdiff-check.sh` в `.github/workflows/tests.yml`, проверить `merge-base`, `ci-gate.php` и `ci-negatives.sh`
1. В `.github/workflows/tests.yml`:
   - Проверить шаг вычисления `needs.impact.outputs.base` в job `impact` (и подготовку `storage/hybrid/ci/contracts-base` на `L397-405`):
     - Убедиться, что для `pull_request` используется `git merge-base "$PR_BASE" HEAD` (а не сырой HEAD целевой ветки, который мог уйти вперёд!), а для `push` — `BEFORE` при условии, что это предок `HEAD` (или `git merge-base`). Если в `L397-405` используется `BASE`, явно проверить/нормализовать: `if [ -n "$BASE" ]; then MERGE_BASE=$(git merge-base "$BASE" HEAD 2>/dev/null || echo "$BASE"); fi` и извлекать архив из `$MERGE_BASE`!
   - В job `contracts` добавить шаг кэширования бинарника `oasdiff` (рядом с `Composer download cache` `L419-424`, используя тот же pinned SHA `actions/cache@0057852bfaa89a56745cba8c7296529d2fc39830 # v4`!):
     ```yaml
     - name: oasdiff binary cache
       uses: actions/cache@0057852bfaa89a56745cba8c7296529d2fc39830 # v4
       with:
         path: storage/hybrid/tools/bin
         key: oasdiff-${{ runner.os }}-${{ runner.arch }}-${{ hashFiles('architecture/manifests/oasdiff-tool.json') }}
     ```
   - Сразу после шага `Contract compatibility N/N-1` (`L452-453`) добавить блокирующий шаг **без `continue-on-error: true`**:
     ```yaml
     - name: OpenAPI 3.1 breaking-change check (oasdiff N/N-1)
       run: bash tools/bin/lib/oasdiff-check.sh --base-dir=storage/hybrid/ci/contracts-base --head-dir=contracts
     ```
2. В `tools/tests/ci-gate.php`:
   - Убедиться, что `'contracts'` остаётся в `const REQUIRED` (`L14`) и не попадает в `SKIPPABLE`. Добавить/уточнить комментарий, что job `contracts` включает блокирующий OpenAPI 3.1 `oasdiff` N/N-1 gate.
3. В `tools/tests/ci-negatives.sh`:
   - В секции `B2` / `B9` добавить проверку, что `.github/workflows/tests.yml` содержит вызов `bash tools/bin/lib/oasdiff-check.sh --base-dir=storage/hybrid/ci/contracts-base --head-dir=contracts` внутри job `contracts` и что на этом шаге **отсутствует** `continue-on-error: true`, а также проверить `tools/bin/gate` на наличие вызова `oasdiff-check.sh`.

### Шаг 5. Создать `tools/tests/oasdiff-gate.sh` (`chmod +x`)
Реализовать полный автономный тестовый скрипт (`S13` §3.4), работающий на временных копиях `contracts/` (`mktemp -d` + `trap 'rm -rf "$TMP"' EXIT`):
1. **Кейс 1 (Manifest integrity):** проверяет `architecture/manifests/oasdiff-tool.json` — валидный JSON, версия semver, `linux_amd64` и `linux_arm64` содержат реальные 64-hex `sha256` (никаких placeholder-ов `<...>` или `0000...`).
2. **Кейс 2 (Unchanged baseline = fast pass):** копирует `contracts/` в `base` и `head` без изменений → `bash tools/bin/lib/oasdiff-check.sh --base-dir="$TMP/base" --head-dir="$TMP/head"` возвращает **`exit 0`**.
3. **Кейс 3 (Позитив — аддитивное расширение OpenAPI):** в `$TMP/head/school/http/v1/openapi.generated.json` добавляет новый опциональный query-параметр или новый путь `POST /internal/v1/wire/school.additive.probe` (валидный OpenAPI 3.1) → `oasdiff-check.sh` возвращает **`exit 0`**.
4. **Кейс 4 (Негатив #1 — breaking change: удаление operation / обязательного поля ответа):** в `$TMP/head/school/http/v1/openapi.generated.json` удаляет один из существующих `paths` (или обязательное свойство в response schema `200`) → `oasdiff-check.sh` возвращает **`exit 1`** и выводит breaking-диагностику с упоминанием `school`.
5. **Кейс 5 (Негатив #2 — удаление всего `openapi.generated.json` сервиса):** удаляет `$TMP/head/school/http/v1/openapi.generated.json` → `oasdiff-check.sh` возвращает **`exit 1`** и сообщение об удалении контракта.
6. **Кейс 6 (Негатив #3 — битый SHA-256 checksum):** создаёт временный манифест с неверным 64-hex `sha256` и локальным dummy-архивом (`EDUFY_OASDIFF_ARCHIVE_URL=file://...`) + чистый кэш → `oasdiff-check.sh` отказывается запускать непроверенный бинарник (`exit 1`, `"SHA-256 mismatch"`).
7. **Кейс 7 (Негатив #4 — недоступный бинарник offline):** при несуществующем `--bin=/nonexistent/oasdiff` → `exit 1` (fail-closed, никакого silent skip).

### Шаг 6. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T40.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "contract_gate_verification",
  "reason": "Added blocking oasdiff N/N-1 contract gate in tools/bin/gate and .github/workflows/tests.yml with pinned SHA-256 manifest",
  "commands": [
    "php tools/bin/contracts check",
    "php tools/bin/contracts export --check",
    "bash tools/tests/oasdiff-gate.sh"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - Все проверки `tools/tests/ci-gate.php` (`REQUIRED == jobs == ci-gate.needs`).
  - Все 9 блоков `B1..B9` в `tools/tests/ci-negatives.sh`.
  - Существующие шаги `contracts check`, `contracts export --check`, `contracts compat` в `tools/bin/gate` и `.github/workflows/tests.yml`.
- **Намеренно дополняются:**
  - `tools/tests/ci-negatives.sh`: добавлена проверка наличия блокирующего `oasdiff-check.sh` (без `continue-on-error`) в `.github/workflows/tests.yml` и `tools/bin/gate`.
  - Новый тест `tools/tests/oasdiff-gate.sh`: все 7 позитивных и негативных сценариев `oasdiff`.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T40` и выполнить:

```bash
# 1. Тест oasdiff gate (из execution.json)
bash tools/tests/oasdiff-gate.sh 2>&1 | tee storage/hybrid/modernization/T40/oasdiff-gate.log

# 2. Тест ci-gate.php (из execution.json — прогон с полным валидным NEEDS)
NEEDS=$(php -r '$n=[]; foreach (["impact","workspace","isolation","db-clean-install","test-contours","contracts","service-suites","quality","ci-negatives","composer-audit","secret-scan","target-architecture"] as $j) { $n[$j]=["result"=>"success","outputs"=>[]]; } echo json_encode($n);') IMPACT_ANY=true php tools/tests/ci-gate.php 2>&1 | tee storage/hybrid/modernization/T40/ci-gate.log

# 3. Проверка ci-negatives (B9 + oasdiff wiring check)
docker compose -f docker/compose.tools.yaml run --rm -T --entrypoint bash tools tools/tests/ci-negatives.sh 2>&1 | tee storage/hybrid/modernization/T40/ci-negatives.log

# 4. Проверка синтаксиса скриптов
bash -n tools/bin/lib/oasdiff-check.sh && bash -n tools/bin/gate && bash -n tools/tests/oasdiff-gate.sh 2>&1 | tee storage/hybrid/modernization/T40/bash-syntax.log

# 5. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T40 2>&1 | tee storage/hybrid/modernization/T40/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T40 2>&1 | tee storage/hybrid/modernization/T40/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `oasdiff-gate.sh` подтверждает реальный запуск `oasdiff breaking` с `exit 0` на аддитивном изменении и `exit 1` на breaking-удалении operation/поля, удалении `openapi.generated.json` и битом SHA-256.

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - Все 12 текущих `contracts/<owner>/http/v1/openapi.generated.json` сравниваются с `merge-base`, а неизменённые файлы пропускаются за миллисекунды через `cmp -s`.
  - В CI бинарник `oasdiff` кэшируется через `actions/cache` по хэшу `architecture/manifests/oasdiff-tool.json`.
- **Безопасный откат:**
  - `git checkout .github/workflows/tests.yml tools/bin/gate tools/tests/ci-gate.php tools/tests/ci-negatives.sh` + удаление 3 новых файлов (`oasdiff-check.sh`, `oasdiff-tool.json`, `oasdiff-gate.sh`).

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T40.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] `architecture/manifests/oasdiff-tool.json` содержит реальные проверенные 64-hex SHA-256 checksums для `linux_amd64` и `linux_arm64` (никаких placeholder-ов, `:latest` или unverified `curl | sh`).
- [ ] `tools/bin/lib/oasdiff-check.sh` падает fail-closed (`exit 1`) при битом SHA-256, при недоступном бинарнике (никакого silent skip!), при breaking-изменении и при удалении `openapi.generated.json`.
- [ ] В `.github/workflows/tests.yml` шаг `oasdiff-check.sh` подключён в job `contracts` **без** `continue-on-error: true`, с `merge-base` и pinned `actions/cache@0057852bfaa89a56745cba8c7296529d2fc39830`.
- [ ] `tools/tests/ci-gate.php` и `tools/tests/ci-negatives.sh` подтверждают, что `REQUIRED == jobs == ci-gate.needs` и что `oasdiff-check.sh` реально присутствует в workflow и `tools/bin/gate`.
- [ ] Ни один `contracts/<owner>/http/v1/openapi.generated.json` и ни один `GEN`-файл не изменён в `T40`.
