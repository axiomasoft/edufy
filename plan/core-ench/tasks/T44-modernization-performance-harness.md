---
id: T44
slug: modernization-performance-harness
wave: 11
kind: source
depends_on: [T41]
specs: [S00, S18]
audits: [TX, WIRE, OUT, DB, OPS, FILES, CTX]
evidence: plan/core-ench/evidence/T44.json
log_dir: storage/hybrid/modernization/T44
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T44: Воспроизводимый benchmark harness (`tools/bin/core-benchmark`) для замеров p50/p95/p99 и RSS по 8 целевым сценариям

## 1. Цель и наблюдаемый дефект

Создать воспроизводимый, детерминированный и fail-closed инструмент измерения производительности ядра `tools/bin/core-benchmark`, покрывающий **все 8 целевых сценариев** из раздела 2 файла `plan/core-ench/acceptance-matrix.md` (`wire_duplicate_contention`, `ai_runs_request_budget`, `delivery_gap_throughput`, `rls_calendar_reader`, `files_streaming_download`, `identity_docs_accel`, `agent_context_lookup`, `storage_init_parallel`) и пригодный для финальной квалификации в `T46` и будущих сравнений `baseline` vs `candidate`.

Наблюдаемые дефекты в ревизии `6503d7ba675645364dd5475f927e4c42a0a94125`:
1. В каталоге `tools/bin/` отсутствует единый воспроизводимый harness для замеров производительности модернизации (есть только функциональные тесты и timing JSONL для `suite`).
2. Нет декларативного манифеста с фиксированными `seed`, разделением `cold` и `warm` прогонов, квантилями `p50`/`p95`/`p99`, учётом SQL-счётчиков, подключений PG 16, peak PHP RSS (`memory_get_peak_usage(true)` / `/proc/<pid>/status` `VmHWM`) и явными целевыми порогами (`assert_thresholds`) из `plan/core-ench/acceptance-matrix.md:25-36`.
3. Без стандартизированного формата JSON-отчёта (`edufy.core-benchmark.v1`) и режима `compare` невозможно объективно доказать выигрыш модернизации в `T46` и защититься от скрытого отбрасывания упавших итераций или смешивания cold/warm выборок.

## 2. Предусловия и обязательное чтение

### Предусловия
- Барьерная задача `T41` завершена (`plan/core-ench/evidence/T41.json` имеет `"status": "done"`).
- К волне 11 уже реализованы механизмы для 7 из 8 сценариев: `T03` (wire contention), `T13` (`init-storage.php` parallel), `T18` (delivery gap/Equal Jitter), `T23` (Files streaming download), `T24` (`tools/bin/ctx` и `context-pack --compact`), `T27` (RLS на `school.org_calendar_days`), `T35` (`ai.runs.request` deadline budget). Сценарий `identity_docs_accel` (`T43`) выполняется параллельно в волне 11 и полностью интегрируется на барьере `T45` перед сквозным прогоном `T46`.
- `T42` и `T43` могут выполняться параллельно в волне 11: их `write_scope` не пересекаются с `T44`.

### Обязательное чтение перед правками
1. `plan/core-ench/specs/S00-execution-contract.md` (§1, §2, §5 — контракт квитанции `plan/core-ench/evidence/T44.json` и запрет правок вне `write_scope`).
2. `plan/core-ench/specs/S18-qualification.md` (§1.1–§1.5 и §3 целиком — состав файлов, CLI-команды `list`/`run`/`compare`, коды выхода `0`/`1`/`2`, таблица 8 сценариев, JSON-схема `edufy.core-benchmark.v1`, правила cold/warm и детерминированного PRNG `\Random\Engine\Mt19937`).
3. `plan/core-ench/acceptance-matrix.md` (раздел 2 `L25-36` — канонические имена и пороги всех 8 бенчмарков).
4. `plan/core-ench/inventory/baseline.json` (точные digests образов `postgres`, `redis`, `php_base` для блока `environment.images`).

## 3. Строгий `write_scope` и границы

Список файлов скопирован 1-в-1 из `plan/core-ench/write-scopes.json` для `T44` (`uses_gen_set: false`):

### Разрешено модифицировать (`modify`)
- *(список пуст — `T44` не модифицирует существующие файлы)*

### Разрешено создать (`create`)
- `tools/bin/core-benchmark`
- `tools/bin/lib/core-benchmark.php`
- `tools/tests/core-benchmark.php`
- `architecture/manifests/core-benchmark-scenarios.json`

### Квитанция доказательств (`evidence`)
- `plan/core-ench/evidence/T44.json`

### Дополнительное чтение (`read_scope`)
- `plan/core-ench/acceptance-matrix.md`

### Не трогать / Out-of-Scope
- Любой продуктовый код в `packages/`, `modules/`, `apps/`.
- Любые существующие CLI-инструменты в `tools/bin/` (`workspace`, `gate`, `test`, `suite`, `ctx`, `context-pack`, `compose-prod`, `image`).
- `plan/core-ench/acceptance-matrix.md` (в `T44` только чтение; обновление матрицы разрешено только в `T46`).
- Любые сгенерированные файлы из `plan/core-ench/inventory/generated-files.json`.

## 4. Пошаговая инструкция реализации

### Шаг 1. Создать `architecture/manifests/core-benchmark-scenarios.json`
Создать декларативный JSON-манифест (`schema_version: "edufy.core-benchmark-scenarios.v1"`), содержащий строго 8 объектов в массиве/словаре `scenarios`, 1-в-1 соответствующих `plan/core-ench/acceptance-matrix.md:27-36` и `S18` §1.3:
1. `wire_duplicate_contention`: `requires: ["pgsql"]`, `seed: 1001`, `cold_iterations: 1`, `warm_iterations: 20`, `thresholds`: `warm.latency_ms.p95 < 50.0`, `metrics.terminal_busy_writes === 0`, `metrics.replay_status === 200`.
2. `ai_runs_request_budget`: `requires: ["php"]`, `seed: 1002`, `cold_iterations: 1`, `warm_iterations: 15`, `thresholds`: `warm.latency_ms.p99 <= 8000.0`, `metrics.deadline_cutoffs >= 1`.
3. `delivery_gap_throughput`: `requires: ["pgsql"]`, `seed: 1003`, `cold_iterations: 1`, `warm_iterations: 5`, `thresholds`: `metrics.dead_letter_count === 0`, `metrics.equal_jitter_bounds_ok === true`, `metrics.out_of_order_deferrals_total >= 50`.
4. `rls_calendar_reader`: `requires: ["pgsql"]`, `seed: 1004`, `cold_iterations: 2`, `warm_iterations: 50`, `dataset: { schools: 10, days_per_school: 365 }`, `thresholds`: `metrics.explain_initplan === true`, `metrics.rls_overhead_ok === true` (где `rls_overhead_ok` истинно, если `overhead_pct < 5.0 || overhead_ms < 1.0`).
5. `files_streaming_download`: `requires: ["php"]`, `seed: 1005`, `payload_bytes: 33554432`, `cold_iterations: 1`, `warm_iterations: 5`, `thresholds`: `metrics.delta_rss_bytes < 8388608` (`< 8 MiB`).
6. `identity_docs_accel`: `requires: ["php"]`, `seed: 1006`, `cold_iterations: 1`, `warm_iterations: 50`, `thresholds`: `metrics.x_accel_redirect_header_present === true`, `metrics.cache_control_private_no_store === true`, `metrics.body_bytes === 0`.
7. `agent_context_lookup`: `requires: ["php"]`, `seed: 1007`, `cold_iterations: 1`, `warm_iterations: 20`, `thresholds`: `metrics.reduction_pct >= 75.0`, `metrics.progressive_l1_l2_bytes <= 16896`, `warm.latency_ms.p95 < 300.0`.
8. `storage_init_parallel`: `requires: ["php"]` (и опциональный `docker` режим при наличии `docker/php/init-storage.php` + 14 временных каталогов с параллельностью 4 vs 1), `seed: 1008`, `services_count: 14`, `parallelism: 4`, `cold_iterations: 1`, `warm_iterations: 3`, `thresholds`: `metrics.idempotent_rerun_ok === true`, `metrics.parallel_4_ms < metrics.serial_1_ms`.

Каждый сценарий в манифесте содержит поля: `id`, `description`, `requires`, `seed`, `cold_iterations`, `warm_iterations`, `thresholds` (массив правил `{ "metric": "<dot.path>", "op": "<|<=|==|>=|>", "target": <number|bool> }`).

### Шаг 2. Создать библиотеку `tools/bin/lib/core-benchmark.php`
Реализовать в namespace `EdufyTools\CoreBenchmark` чистые, тестируемые функции и классы без бута Laravel на уровне самого движка:
1. **Загрузка и валидация манифеста `loadScenarioManifest(string $path): array`:**
   - Fail-closed проверка `schema_version === 'edufy.core-benchmark-scenarios.v1'`, наличия ровно 8 обязательных ID сценариев, неотрицательных `seed`, `cold_iterations >= 1`, `warm_iterations >= 1`, непустых `thresholds` с валидным `op` из `['<', '<=', '==', '>=', '>']`.
2. **Статистика квантилей `computePercentiles(array $samples): array`:**
   - Вычисляет `p50`, `p95`, `p99`, `min`, `max`, `mean` методом линейной интерполяции (отсортированный массив, индекс `p * (n - 1)`, интерполяция между `floor` и `ceil`, округление до 3 знаков).
   - Пустой массив → бросает `RuntimeException` (запрещено возвращать `0` для пустого прогона!).
3. **Детерминированный PRNG `createDeterministicRandomizer(int $seed): \Random\Randomizer`:**
   - Использует строго `new \Random\Randomizer(new \Random\Engine\Mt19937($seed))`. Никаких `rand()`, `mt_rand()`, `random_int()` внутри генераторов данных/задержек!
4. **Сбор метрик окружения и процесса `collectEnvironmentMetadata(string $root): array`:**
   - Собирает `hostname` (или `redacted` при `EDUFY_BENCHMARK_REDACT_HOST=1`), `os` (`php_uname('s r m')`), `cpu_model` (`/proc/cpuinfo`), `cpu_cores`, `memory_total_mib` (`/proc/meminfo`), `php_version` (`PHP_VERSION`), `docker_version`, `compose_version`, `images` (из `plan/core-ench/inventory/baseline.json`), `git_commit` (`git rev-parse HEAD`), `dirty_tree` (`git status --porcelain !== ''`).
   - Вспомогательная функция `readPeakRssBytes(?int $pid = null): int` читает `VmHWM` из `/proc/<pid>/status` (в байтах) с fallback на `memory_get_peak_usage(true)`.
5. **Оценка порогов и разделение Cold/Warm (`runScenario(...)`):**
   - Выполняет `cold_iterations` прогонов в свежих дочерних процессах (или со сбросом состояния), собирает `cold.latency_ms`.
   - Если указан `--warmup=N` (`N > 0`), выполняет `N` прогревочных итераций (не попадающих ни в `cold`, ни в `warm`).
   - Выполняет `warm_iterations` прогонов, собирает `warm.latency_ms`.
   - **Строгий запрет смешивания и скрытия ошибок (`S18` §1.5):**
     - `cold` и `warm` хранятся раздельно.
     - При ошибке (`exit_code !== 0` или исключении) в **любой** итерации (включая warmup!) фиксирует `failed_iterations > 0` и выставляет сценарию `"status": "fail"` (никогда не отбрасывает выбросы/ошибки!).
     - При отсутствии требуемой зависимости из `requires` (например PG 16 недоступен для `wire_duplicate_contention` / `delivery_gap_throughput` / `rls_calendar_reader`) бросает `EnvironmentUnavailableException` → CLI возвращает **код выхода `2`** и ставит `"status": "unavailable"` (никогда не `pass` и не `skipped`!).
6. **Реализации 8 исполнителей сценариев (`executeScenario(string $id, array $spec, array $options): array`):**
   - `agent_context_lookup`: запускает реальные CLI `php tools/bin/ctx locate jrn_marks`, `php tools/bin/ctx locate ai.runs.decide`, `php tools/bin/ctx slice ai.runs.decide`, `php tools/bin/context-pack Journal --compact` vs полный `php tools/bin/context-pack Journal` (во временный каталог в `storage/hybrid/modernization/T44/tmp/` или `sys_get_temp_dir()`), замеряет точные байты и `latency_ms`.
   - `storage_init_parallel`: запускает реальный `php docker/php/init-storage.php <dir>` на 14 изолированных временных каталогах — последовательно (`parallelism = 1`) и параллельно по `4` процесса (`proc_open`, `parallelism = 4`), затем проверяет идемпотентный повторный запуск (`idempotent_rerun_ok`) с сохранением пользовательского sentinel-файла внутри `app/private/`.
   - `files_streaming_download`: создаёт детерминированный файл ровно `32 MiB` (`33554432` байт из `Mt19937($seed)`) во временном каталоге, в дочернем PHP-процессе вызывает потоковую выдачу (`FilesDisk` / `ServeReceipt` или `ReadableFileBytes` stream в `/dev/null`) и замеряет `delta_rss_bytes` (`peak_rss_after - rss_before`).
   - `identity_docs_accel`: создаёт временное дерево приватной документации с `manifest.json` и 50 путями `.html`/`.js`/`.css`, запускает `PrivateDocumentation($tmpRoot, true)->read(...)` в дочернем процессе с автолоадером `apps/identity/vendor/autoload.php`, замеряет `latency_ms`, `peak_php_rss_bytes`, проверяет `X-Accel-Redirect`, `Cache-Control: private, no-store` и пустое тело `body_bytes === 0`. (Если `T43` ещё не влит на момент локального теста `T44`, сценарий проверяет наличие сигнатуры `PrivateDocumentation` и возвращает `EnvironmentUnavailableException` / `exit 2`, а после барьера `T45` проходит с `exit 0`!)
   - `ai_runs_request_budget`: запускает `AiCore` `RunRequestsHandlers` (или `RunRequestObservations` + `Deadline`) с детерминированным latency-stub (`Mt19937(1002)`) и бюджетом `8000 ms`, замеряя `latency_ms`, `downstream_http_calls`, `deadline_cutoffs`.
   - `wire_duplicate_contention`: подключается к disposable PostgreSQL (`PGHOST`/`DB_HOST`, fail-closed `exit 2` при отсутствии PG), держит lock-барьер `PostgresIdempotencyRegistry::runCommand()` в первом процессе на `UUIDv5(1001, i)` и бьёт вторым процессом — замеряет `latency_ms` ответа `409 command_in_progress`, проверяет `0` terminal busy-записей и `200` replay после release.
   - `delivery_gap_throughput`: на disposable PG вставляет 50 gap-ревизий `R+1..R+50` в `integration.deliveries`, прогоняет `FencedConsumer` / `integration.releasedelivery`, проверяет `dead_letter_count === 0`, `out_of_order_deferrals_total >= 50`, `equal_jitter_bounds_ok === true`, затем доставляет `R` и фиксирует восстановление порядка.
   - `rls_calendar_reader`: на disposable PG засевает `10 × 365 = 3650` строк `school.org_calendar_days`, прогоняет `cold=2`, `warm=50` индексированных чтений под `school_runtime` (с активным RLS + `TenantSqlTransaction`) vs `rls_off` (без RLS), парсит `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` на наличие `InitPlan` (`explain_initplan === true`) и вычисляет `overhead_ms` и `overhead_pct`.
7. **Сравнение отчётов `compareReports(array $baseline, array $candidate): array`:**
   - Сравнивает `p50`/`p95`/`p99` и ключевые метрики каждого общего сценария, выдаёт дельты (`delta_ms`, `delta_pct`) и регрессионный статус.

### Шаг 3. Создать CLI `tools/bin/core-benchmark`
Сделать файл исполняемым (`chmod +x tools/bin/core-benchmark`, shebang `#!/usr/bin/env php`):
- Подкоманды точно по `S18` §1.2:
  - `list` — печатает все 8 сценариев с `seed`, `requires`, `cold`/`warm` и порогами (или `--json`).
  - `run --all [--out=<path>] [--warmup=<n>] [--iterations=<n>] [--seed=<n>]`
  - `run --scenario=<id> [--out=<path>] [--warmup=<n>] [--iterations=<n>] [--seed=<n>]`
  - `compare <baseline.json> <candidate.json> [--out=<diff.json>]`
- Коды выхода строго по `S18` §1.2:
  - `0`: все запрошенные сценарии выполнены (`failed_iterations === 0`) и все пороги `thresholds` прошли.
  - `1`: ошибка итерации, нарушение порога или некорректный ввод.
  - `2`: отсутствует требуемая инфраструктура (PG 16 / Docker / непроинтегрированный компонент) — **никогда не возвращать `0` и не писать `"status": "pass"` или `"skipped"`!**
- При передаче `--out=<path>` создавать родительский каталог (если его нет) и писать отформатированный JSON (`JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`) со схемой `edufy.core-benchmark.v1` из `S18` §1.4.

### Шаг 4. Создать самотест `tools/tests/core-benchmark.php`
Создать автономный PHP-тест (запускается `php tools/tests/core-benchmark.php`), проверяющий:
1. Валидность `architecture/manifests/core-benchmark-scenarios.json` (ровно 8 сценариев, имена 1-в-1 совпадают с `plan/core-ench/acceptance-matrix.md`, у каждого есть `seed` и `thresholds`).
2. `computePercentiles()`: точность linear interpolation на эталонных выборках `[10, 20, 30, 40, 50]` и отказ на пустой выборке.
3. Разделение `cold` и `warm` и правило нулевой терпимости к ошибкам: искусственная failed-итерация обязана перевести сценарий в `"status": "fail"` (`exit 1`), а недоступность среды — в `"status": "unavailable"` (`exit 2`), никогда в `"pass"` или `"skipped"`.
4. Детерминированность PRNG: два запуска с одинаковым `seed` дают идентичную последовательность тестовых данных.
5. Живой прогон CLI:
   - `php tools/bin/core-benchmark list` → `exit 0`, выводит все 8 ID.
   - `php tools/bin/core-benchmark run --scenario=agent_context_lookup --iterations=5 --out=<tmp>/bm.json` → `exit 0`, валидная схема `edufy.core-benchmark.v1`, `reduction_pct >= 75.0`, `progressive_l1_l2_bytes <= 16896`, `warm.latency_ms.p95 < 300.0`.
   - `php tools/bin/core-benchmark run --scenario=storage_init_parallel --iterations=2 --out=<tmp>/bm-init.json` → `exit 0`, `idempotent_rerun_ok === true`.
   - `php tools/bin/core-benchmark compare <bm1.json> <bm2.json>` → `exit 0`, корректный JSON diff.

### Шаг 5. Оформить `canonical_metadata_deltas` и квитанцию `plan/core-ench/evidence/T44.json`
В `plan/core-ench/evidence/T44.json` указать `canonical_metadata_deltas` для барьера `T45`:
```json
"canonical_metadata_deltas": [
  {
    "target_barrier": "T45",
    "kind": "benchmark_manifest_registration",
    "reason": "Added architecture/manifests/core-benchmark-scenarios.json and tools/bin/core-benchmark",
    "commands": [
      "php tools/bin/workspace check",
      "php tools/tests/core-benchmark.php"
    ]
  }
]
```

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- Существующие тесты репозитория не изменяются (`modify: []`).
- Все существующие CLI (`tools/bin/ctx`, `tools/bin/context-pack`, `docker/php/init-storage.php`) используются в режиме read-only / временных каталогов и не оставляют мусора в дереве репозитория.

## 6. Новые проверки и команды верификации

Создать каталог `mkdir -p storage/hybrid/modernization/T44` и выполнить:

1. **Самотест harness-а:**
   ```bash
   php tools/tests/core-benchmark.php \
     | tee storage/hybrid/modernization/T44/core-benchmark-selftest.log
   ```
   Ожидаемый результат: `exit 0`, все assertions пройдены, `0 skipped`.
2. **Проверка списка всех 8 сценариев:**
   ```bash
   php tools/bin/core-benchmark list \
     | tee storage/hybrid/modernization/T44/list.log
   ```
   Ожидаемый результат: `exit 0`, перечислены все 8 сценариев из `plan/core-ench/acceptance-matrix.md`.
3. **Реальный прогон host-сценариев (`agent_context_lookup`, `storage_init_parallel`, `files_streaming_download`):**
   ```bash
   php tools/bin/core-benchmark run --scenario=agent_context_lookup \
     --out=storage/hybrid/modernization/T44/agent-context-lookup.json \
     | tee storage/hybrid/modernization/T44/agent-context-lookup.log
   php tools/bin/core-benchmark run --scenario=storage_init_parallel \
     --out=storage/hybrid/modernization/T44/storage-init-parallel.json \
     | tee storage/hybrid/modernization/T44/storage-init-parallel.log
   php tools/bin/core-benchmark run --scenario=files_streaming_download \
     --out=storage/hybrid/modernization/T44/files-streaming-download.json \
     | tee storage/hybrid/modernization/T44/files-streaming-download.log
   ```
   Ожидаемый результат: `exit 0` на каждом; JSON-отчёты соответствуют схеме `edufy.core-benchmark.v1` и соблюдают все пороги.
4. **Проверка контракта плана:**
   ```bash
   php tools/bin/plan-check --verify-diff T44 | tee storage/hybrid/modernization/T44/plan-check-diff.log
   php tools/bin/plan-check --verify-evidence T44 | tee storage/hybrid/modernization/T44/plan-check-evidence.log
   ```
   Ожидаемый результат: `exit 0`.

## 7. Совместимость и безопасный откат

- **Обратная совместимость:** задача создаёт только 4 новых автономных инструментальных файла и не влияет на runtime ни одного из 14 сервисов.
- **Безопасный откат:** удаление 4 созданных файлов (`tools/bin/core-benchmark`, `tools/bin/lib/core-benchmark.php`, `tools/tests/core-benchmark.php`, `architecture/manifests/core-benchmark-scenarios.json`) полностью откатывает `T44` без побочных эффектов.

## 8. Ловушки ревьюера

Чеклист для `reviewer_traps_verified` в `plan/core-ench/evidence/T44.json`:
1. **Ровно 8 сценариев 1-в-1 с `plan/core-ench/acceptance-matrix.md`:** `wire_duplicate_contention`, `ai_runs_request_budget`, `delivery_gap_throughput`, `rls_calendar_reader`, `files_streaming_download`, `identity_docs_accel`, `agent_context_lookup`, `storage_init_parallel`.
2. **Строгое разделение `cold` и `warm`:** в JSON-отчёте отдельные объекты `cold.latency_ms.{p50,p95,p99}` и `warm.latency_ms.{p50,p95,p99}`; смешивание запрещено.
3. **Запрет тихого отбрасывания ошибок и `skipped`:** любая упавшая итерация даёт `"status": "fail"` (`exit 1`); недоступность окружения даёт `"status": "unavailable"` (`exit 2`), никогда `pass` и никогда `skipped`.
4. **Детерминированный PRNG:** используется `\Random\Engine\Mt19937($seed)` с фиксированными `seed` `1001..1008`, без недетерминированного `rand()`/`random_int()`.
5. **Полнота телеметрии:** отчёт включает `environment` (OS, CPU, RAM, PHP, Docker, Compose, digests образов из `baseline.json`), `db_queries`, `pg_connections`, `peak_php_rss_bytes` и `thresholds[]`.
6. **Логи и артефакты вне пакетов:** временные файлы и отчёты пишутся только в `storage/hybrid/modernization/T44/` или `/tmp` с очисткой, никогда внутрь `packages/`, `modules/` или `apps/`.
7. **Строгий `write_scope`:** `modify: []`, созданы ровно 4 разрешённых файла + `plan/core-ench/evidence/T44.json`; `plan-check --verify-diff T44` и `--verify-evidence T44` вернули `exit 0`.
