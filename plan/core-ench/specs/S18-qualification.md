# S18: Воспроизводимые замеры производительности (`T44`) и финальная аварийно-релизная квалификация (`T46`)

> **Применяется к задачам:** `T44` (wave 11), `T46` (wave 13 — финальная квалификация)
> **Реальные исходники (`6503d7ba6`):**
> - `plan/core-ench/acceptance-matrix.md:1-36` (15 аварийных сценариев `F01..F15` + 8 бенчмарков)
> - `plan/core-ench/inventory/baseline.json:1-77` (версии образов, PHP `~8.5.0`, Laravel `v13.35.0`, триггеры отложенных выносов)
> - `plan/core-ench/execution.json` и `plan/core-ench/write-scopes.json`
> - `docs/development/testing/suites.md` (правила scoped -> full/image/release checkpoints)

---

## 1. Воспроизводимый Benchmark Harness (`T44`: `tools/bin/core-benchmark`)

### 1.1. Состав файлов (`write_scope` `T44`)
- `architecture/manifests/core-benchmark-scenarios.json` — декларативный каталог всех 8 сценариев, детерминированных seed-ов, объёмов данных, целевых порогов и типов замеров.
- `tools/bin/lib/core-benchmark.php` — движок выполнения и статистики (квантили p50/p95/p99 методом linear interpolation, учёт cold vs warm, сбор SQL-счётчиков, подключений PG, peak PHP RSS `memory_get_peak_usage(true)` / `/proc/<pid>/status` VmHWM, сбор метаданных железа и версий образов).
- `tools/bin/core-benchmark` — CLI-входная точка.
- `tools/tests/core-benchmark.php` — самотест harness-а (проверка валидации манифеста, расчёта p50/p95/p99, запрета скрытия failed-итераций, воспроизводимости JSON-вывода).

### 1.2. CLI-интерфейс `tools/bin/core-benchmark`

```bash
php tools/bin/core-benchmark list
php tools/bin/core-benchmark run --all --out=storage/hybrid/modernization/T44/benchmark.json
php tools/bin/core-benchmark run --scenario=agent_context_lookup --warmup=3 --iterations=15 --out=...
php tools/bin/core-benchmark run --scenario=wire_duplicate_contention --seed=20261129 --out=...
php tools/bin/core-benchmark compare <baseline.json> <candidate.json> [--out=<diff.json>]
```

- Выход `0` — только если все запрошенные сценарии выполнились успешно (`failed_iterations === 0`) и все обязательные целевые пороги (`assert_thresholds`) соблюдены.
- Выход `1` — провал итерации или нарушение порога.
- Выход `2` — отсутствие требуемого окружения (например PG 16 или Docker недоступен для PG/Docker-сценария — **никогда не маскировать как `pass` или `skipped`!**).

### 1.3. Каталог 8 воспроизводимых сценариев (`architecture/manifests/core-benchmark-scenarios.json`)

Все 8 сценариев обязаны 1-в-1 соответствовать разделу 2 файла `plan/core-ench/acceptance-matrix.md`:

| ID сценария | Контур / Зависимость | Детерминированный dataset & fault seed | Cold / Warm прогоны | Измеряемые метрики и целевой сигнал |
|---|---|---|---|---|
| `wire_duplicate_contention` | PG 16 (`Billing` / `PostgresIdempotencyRegistry`) | `seed=1001`, 1 удерживаемый lock-барьер на `operation_id = UUIDv5(seed, i)`, 2-й процесс бьёт параллельно | `cold=1`, `warm=20` | `latency_ms` (`p50/p95/p99`), `pg_active_connections`, `db_queries`: lock-admission `409` `p95 < 50 ms` (вместо `1000 ms` `lock_timeout`) |
| `ai_runs_request_budget` | `AiCore` (`RunRequestsHandlers` с детерминированным latency-stub `seed=1002`) | `seed=1002`, цепочка вызовов `identity + school + commerce` с бюджетом `sensitive = 8000 ms` и инъекцией медленного downstream | `cold=1`, `warm=15` | `latency_ms` (`p50/p95/p99`), `downstream_http_calls`, `deadline_cutoffs`: укладывается в `<= 8000 ms`, `Edufy-Deadline-Remaining-Ms` отсекает просроченные шаги |
| `delivery_gap_throughput` | PG 16 (`integration.deliveries` + `FencedConsumer`) | `seed=1003`, ровно 50 `out_of_order` gap-ревизий перед доставкой ревизии `R` | `cold=1`, `warm=5` | `latency_ms`, `dead_letter_count === 0`, `out_of_order_deferrals_total`, `db_queries`, `equal_jitter_bounds_ok === true` |
| `rls_calendar_reader` | PG 16 (`school.org_calendar_days` под `school_runtime` vs `without_rls`) | `seed=1004`, 10 школ × 365 дней = 3 650 строк, индексированный запрос `ScheduleSourceReader` / `ClassTermContextEloquentReader` | `cold=2`, `warm=50` | `latency_ms` (`p50/p95/p99`) для `rls_on` vs `rls_off`, `overhead_ms`, `overhead_pct`, `explain_initplan === true`: `p95` оверхед `< +5%` или `< +1.0 ms` |
| `files_streaming_download` | `Files` (`ServeReceipt` / streaming handler) | `seed=1005`, детерминированный файл ровно `32 MiB` (`33 554 432` байт), сгенерированный из PRNG-потока по `seed` | `cold=1`, `warm=5` | `peak_php_rss_bytes`, `delta_rss_bytes`, `latency_ms`: `delta_rss_bytes < 8 MiB` (постоянный RSS вместо `+32 MiB` буфера в PHP!) |
| `identity_docs_accel` | `Identity` (`DocumentationController` + Nginx `X-Accel-Redirect`) | `seed=1006`, 50 запросов статических ассетов `.js`/`.css`/`.html` из `/documentation/` с валидной админ-сессией | `cold=1`, `warm=50` | `latency_ms` (`p50/p95/p99`), `peak_php_rss_bytes`, `x_accel_redirect_header_present === true`, `cache_control === "private, no-store"` |
| `agent_context_lookup` | Host / Tools (без PG и без Docker) | `seed=1007`, запросы `ctx locate jrn_marks`, `ctx locate ai.runs.decide`, `ctx slice ai.runs.decide`, `context-pack Journal --compact` vs полный `context-pack Journal` | `cold=1`, `warm=20` | `output_bytes`, `reduction_pct`, `latency_ms` (`p50/p95/p99`): `reduction_pct >= 75.0%`, `slice_bytes <= 16896` (`16.5 КБ`), `p95 < 300 ms` |
| `storage_init_parallel` | Docker (`docker/php/init-storage.php` для 14 сервисов) | `seed=1008`, 14 чистых tmpfs/volume каталогов, параллельность `4` vs последовательный запуск `1` | `cold=1`, `warm=3` | `total_wall_ms`, `parallel_4_ms`, `serial_1_ms`, `speedup_ratio`, `idempotent_rerun_ok === true` |

### 1.4. Схема выходного JSON-отчёта `tools/bin/core-benchmark`

```json
{
  "schema_version": "edufy.core-benchmark.v1",
  "run_id": "bm20261205120000",
  "recorded_at_utc": "2026-12-05T12:00:00Z",
  "git_commit": "6503d7ba675645364dd5475f927e4c42a0a94125",
  "dirty_tree": false,
  "environment": {
    "hostname": "redacted-or-ci-runner",
    "os": "Linux 6.x x86_64",
    "cpu_model": "AMD EPYC / Intel ...",
    "cpu_cores": 8,
    "memory_total_mib": 32768,
    "php_version": "8.5.x",
    "docker_version": "27.x",
    "compose_version": "2.30.x",
    "images": {
      "postgres": "pgvector/pgvector:pg16@sha256:a36250871de0833b8757561c72f2477ef1ddd1101afa4e617fb552e0de514c6b",
      "redis": "redis:7-alpine@sha256:6ab0b6e7381779332f97b8ca76193e45b0756f38d4c0dcda72dbb3c32061ab99",
      "php_base": "serversideup/php:8.5-fpm-nginx@sha256:185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295"
    }
  },
  "summary": {
    "total": 8,
    "passed": 8,
    "failed": 0,
    "status": "pass"
  },
  "scenarios": {
    "agent_context_lookup": {
      "status": "pass",
      "seed": 1007,
      "cold": {
        "iterations": 1,
        "latency_ms": { "p50": 42.1, "p95": 42.1, "p99": 42.1 }
      },
      "warm": {
        "iterations": 20,
        "latency_ms": { "p50": 24.3, "p95": 31.8, "p99": 36.2 }
      },
      "metrics": {
        "full_context_pack_bytes": 84120,
        "progressive_l1_l2_bytes": 11420,
        "reduction_pct": 86.42,
        "db_queries_avg": 0,
        "pg_connections_peak": 0,
        "peak_php_rss_bytes": 18874368
      },
      "thresholds": [
        { "name": "reduction_pct >= 75", "actual": 86.42, "passed": true },
        { "name": "progressive_l1_l2_bytes <= 16896", "actual": 11420, "passed": true },
        { "name": "warm.latency_ms.p95 < 300", "actual": 31.8, "passed": true }
      ]
    }
  }
}
```

### 1.5. Правила расчёта и запрет на искажение замеров
- **Cold и Warm строго разделены:** первый запуск (сброшенный OPcache / пустой PG buffer / свежий процесс) записывается в `cold`, прогретые итерации — в `warm`. Смешивать их в один массив запрещено.
- **Нет тихого отбрасывания ошибок:** если хотя бы одна итерация вернула ненулевой exit / исключение, весь сценарий получает `"status": "fail"`.
- **Детерминированные генераторы:** все тестовые данные и задержки генерируются детерминированным PRNG (`\Random\Engine\Mt19937($seed)`), без `rand()`/`random_int()`.

---

## 2. Протокол финальной квалификации (`T46`: `plan/core-ench/evidence/final-qualification.json`)

`T46` — завершающая задача волны 13 (`kind: qualification`, `depends_on: [T45]`). Она не добавляет новый продуктовый код; её единственная цель — собрать неопровержимый, воспроизводимый пакет доказательств готовности всего модернизированного ядра.

### 2.1. Строгий порядок эскалации проверок (`docs/development/testing/suites.md`)

`T46` обязана выполнить все 5 этапов **последовательно**, сохраняя полные логи в `storage/hybrid/modernization/T46/`:

1. **Этап 1 — Целостность плана и квитанций всех предшествующих задач (`T01..T45`):**
   - `php tools/bin/plan-check --all`
   - Проверка наличия `plan/core-ench/evidence/T01.json .. T45.json`, у каждой `"status": "done"` и 0 `skipped`/`not-run`.
2. **Этап 2 — Архитектурные, контрактные и статические gates:**
   - `php tools/bin/workspace check`
   - `php tools/bin/contracts check`
   - `php tools/bin/docs-check`
   - `php tools/tests/static-arch/run.php`
   - `php tools/bin/gate` (включая `tools/bin/isolation` + Deptrac + ShipMonk + `isolation-gate.php` для всех 14 сервисов).
3. **Этап 3 — Все 15 аварийных и конкурентных сценариев `F01..F15` (`plan/core-ench/acceptance-matrix.md`):**
   - Каждый сценарий `F01`..`F15` запускается своей точной командой из таблицы `plan/core-ench/acceptance-matrix.md:9-23` с записью индивидуального лога в `storage/hybrid/modernization/T46/F01.log .. F15.log`.
   - Для каждого сценария фиксируется фактический `binding_mode` (`live` / `double` / `mixed` / `unavailable`), `exit_code`, число assertions/tests, `skipped === 0` и `duration_ms`.
4. **Этап 4 — Замеры производительности (`T44`):**
   - `php tools/bin/core-benchmark run --all --out=storage/hybrid/modernization/T46/benchmark.json`
   - Проверка, что все 8 бенчмарков имеют `"status": "pass"` и все пороги выполнены.
5. **Этап 5 — Образный и релизный checkpoint (`image` + `release-acceptance` + `release-admit`):**
   - Сборка и инвентаризация образов с BuildKit attestations (`tools/bin/image build` + `inventory` + `verify-attestations` на OCI/containerd/registry store).
   - `bash tools/tests/release-acceptance.sh --receipts-dir=storage/hybrid/modernization/T46/release-receipts` (контуры `01–08` + проверка `required_binding_mode`).
   - `tools/bin/release-admit` с проверкой digests, attestations и acceptance-квитанций.

### 2.2. Правило нулевой терпимости к `skipped` / `not-run`

> **Абсолютный запрет (`Zero-Tolerance Rule`):**
> - Статусы `skipped`, `incomplete`, `risky`, `no-tests` (кроме явно задокументированных `suites_absent` в `service.json`), `not-run` или `environment-unavailable` **НИКОГДА не могут получить вердикт `pass`**!
> - Итоговый `verdict` в `plan/core-ench/evidence/final-qualification.json` может быть `"qualified"` **ТОЛЬКО** если:
>   - `plan_integrity.passed === true` (`T01..T45` все `"done"`),
>   - `gates.failed === 0`,
>   - `fault_scenarios.passed === 15` и `fault_scenarios.skipped === 0` и `fault_scenarios.not_run === 0`,
>   - `benchmarks.passed === 8` и `benchmarks.failed === 0`,
>   - `release_checkpoint.passed === true`.
> - При любом отклонении итоговый `verdict` обязан быть `"failed"` (или `"blocked"` при отсутствии обязательной инфраструктуры), а статус `plan/core-ench/evidence/T46.json` — `"blocked"`.

### 2.3. Маршрутизация дефектов (запрет ad-hoc фиксов внутри `T46`)

`write_scope` задачи `T46` разрешает изменять **ТОЛЬКО** `plan/core-ench/acceptance-matrix.md`, `plan/core-ench/evidence/final-qualification.json` и `plan/core-ench/evidence/T46.json`.
**КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО** в рамках `T46` «подправлять» PHP-код модулей, пакетов, SQL-миграций, Dockerfile или `tools/bin/*`!

Если на любом шаге `T46` обнаружен дефект (например, провал `F07` по RLS или провал `files_streaming_download` по RSS):
1. Зафиксировать полный отчёт об отказе в `plan/core-ench/evidence/final-qualification.json` в массиве `defect_routing[]`:
   ```json
   {
     "scenario": "F07",
     "owner_task": "T20",
     "owner_spec": "S06",
     "command": "php tools/tests/school-rls-policy.php",
     "exit_code": 1,
     "log_path": "storage/hybrid/modernization/T46/F07.log",
     "summary": "EXPLAIN plan missed InitPlan on school.org_calendar_days under school_runtime",
     "action_required": "Reopen T20, fix policy/index within T20 write_scope, re-run barrier T25/T45, then re-execute T46"
   }
   ```
2. Записать `"verdict": "failed"` в `plan/core-ench/evidence/final-qualification.json` и `"status": "blocked"` в `plan/core-ench/evidence/T46.json`.
3. Остановить квалификацию и вернуть дефект строго в задачу-владелец (`owner_task` по таблице `plan/core-ench/acceptance-matrix.md`), после исправления которой повторно прогоняются затронутый барьер и `T46`.

### 2.4. Схема `plan/core-ench/evidence/final-qualification.json`

```json
{
  "schema_version": "edufy.final-qualification.v1",
  "qualified_at_utc": "2026-12-06T18:00:00Z",
  "candidate_commit": "0123456789abcdef0123456789abcdef01234567",
  "dirty_tree": false,
  "verdict": "qualified",
  "plan_integrity": {
    "plan_check_exit": 0,
    "tasks_total": 45,
    "tasks_done": 45,
    "tasks_blocked": 0
  },
  "gates": {
    "workspace_check": { "exit_code": 0, "log_path": "storage/hybrid/modernization/T46/workspace-check.log" },
    "contracts_check": { "exit_code": 0, "log_path": "storage/hybrid/modernization/T46/contracts-check.log" },
    "docs_check": { "exit_code": 0, "log_path": "storage/hybrid/modernization/T46/docs-check.log" },
    "static_arch": { "exit_code": 0, "log_path": "storage/hybrid/modernization/T46/static-arch.log" },
    "full_gate": { "exit_code": 0, "log_path": "storage/hybrid/modernization/T46/gate.log" }
  },
  "fault_scenarios": {
    "total": 15,
    "passed": 15,
    "failed": 0,
    "skipped": 0,
    "not_run": 0,
    "results": [
      {
        "id": "F01",
        "owner_tasks": ["T12", "T31"],
        "status": "pass",
        "binding_mode": "mixed",
        "synthetic_edges": ["identity-fixture"],
        "exit_code": 0,
        "skipped_count": 0,
        "duration_ms": 14820,
        "log_path": "storage/hybrid/modernization/T46/F01.log"
      }
    ]
  },
  "benchmarks": {
    "report_path": "storage/hybrid/modernization/T46/benchmark.json",
    "total": 8,
    "passed": 8,
    "failed": 0
  },
  "release_checkpoint": {
    "images_built_and_inventoried": 14,
    "attestations_verified": 14,
    "release_acceptance_exit": 0,
    "release_admit_exit": 0,
    "receipts_dir": "storage/hybrid/modernization/T46/release-receipts"
  },
  "defect_routing": []
}
```

## 3. Чеклист ловушек ревьюера
- [ ] `architecture/manifests/core-benchmark-scenarios.json` содержит все 8 сценариев из `plan/core-ench/acceptance-matrix.md` с фиксированными `seed` и явными порогами.
- [ ] `tools/bin/core-benchmark` строго разделяет `cold` и `warm` статистику (`p50`/`p95`/`p99`), записывает `db_queries`, `pg_connections`, `peak_php_rss_bytes` и полные метаданные окружения/образов.
- [ ] В `plan/core-ench/evidence/final-qualification.json` представлены все 15 сценариев `F01..F15` (без пропусков!) и ни один `skipped` или `not-run` не помечен как `pass`.
- [ ] Все логи лежат в `storage/hybrid/modernization/T44/` и `storage/hybrid/modernization/T46/` (вне `packages/`, `modules/`, `apps/`).
- [ ] `T46` не модифицирует никакой продуктовый или инструментальный код вне своего `write_scope`; любые обнаруженные дефекты маршрутизируются в `defect_routing[]` с указанием `owner_task`.
