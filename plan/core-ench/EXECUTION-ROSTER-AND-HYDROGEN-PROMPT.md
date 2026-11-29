# Ростер исполнителей, протокол параллельных волн и `/goal`-промпт для Gemini 4 Hydrogen (`plan/core-ench/`)

---

## 1. Сводка ростера (46 задач, 14 волн — сверено с `execution.json`)

| Роль | Модель | Задач | Профиль задач |
|---|---|---:|---|
| **Супервизор-оркестратор** | **Gemini 4 Hydrogen Low** *(или **Gemini 4 Neon**)* | 46 (оркестрация) | Запуск волн по DAG (`execution.json`), параллельный fan-out до 4 воркеров через `git worktree`, проверка `plan-check --verify-diff` / `--verify-evidence` и команд приёмки, независимое ревью, ведение `PROGRESS.md`, эскалации |
| **Линейный / быстрый исполнитель** | **`gpt-6.2-sol`** | **31** | Контракт и валидатор (`T01`), барьеры (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`), конфигурации/миграции/инфраструктура/CLI/BFF/Dev/CI/тесты/квалификация (`T05`–`T07`, `T09`–`T10`, `T12`–`T13`, `T21`, `T23`–`T24`, `T26`, `T29`–`T32`, `T34`, `T36`–`T40`, `T43`–`T44`, `T46`) |
| **Старший исполнитель** | **`gpt-6.2-astra`** | **15** | Высокорисковые задачи на конкурентность, безопасность PG, транзакции, протоколы и компиляторный анализ: `T02`, `T03`, `T04`, `T11`, `T14`, `T15`, `T16`, `T18`, `T19`, `T20`, `T22`, `T27`, `T28`, `T35`, `T42` |
| **Независимый ревьюер** | **`gpt-6.2-astra`** *(когда автор `gpt-6.2-sol`)* / **`gemini-4-neon`** *(когда автор `gpt-6.2-astra`)* | **46** (+ Double Review на `T46`) | **Строгий инвариант `executor != reviewer` на КАЖДОЙ задаче!** |

---

## 2. Полная матрица назначений по волнам (`T01`–`T46`)

> [!IMPORTANT]
> **Гарантия параллелизма:** во всех 6 параллельных волнах (`Wave 1, 3, 5, 7, 9, 11`) множества `write_scope` всех задач **попарно дизъюнктны (0 пересечений)**, и ни одна `source`-задача не трогает `GEN`-файлы. Для исключения гонок по `.git/index` и рабочему дереву каждая параллельная задача запускается в изолированном `git worktree` (до 4 воркеров одновременно).

| Волна | Режим | ID | Задача | Исполнитель | Ревьюер |
|---:|---|---|---|---|---|
| `W00` | `contract` (seq) | `T01` | Контракт плана, валидатор `tools/bin/plan-check` и юнит-тесты | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W01` | `source` (**parallel**) | `T02` | Закалить `SECURITY DEFINER` (K1 в TX, `pg_temp`, `pg_proc` gate) | `gpt-6.2-astra` | `gemini-4-neon` |
| `W01` | `source` (**parallel**) | `T03` | Неблокирующий `try_lock` (`409 command_in_progress`) + фазы `observeReplay` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W01` | `source` (**parallel**) | `T04` | Fenced `claim_token`, lease и crash-recovery для `IntentWorker` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W01` | `source` (**parallel**) | `T05` | Обязательная Identity-валидация и allowlist в `Student AssistedProcessController` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W01` | `source` (**parallel**) | `T06` | Единый канонический byte store для `FilesDisk` и `FileBytePurge` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W01` | `source` (**parallel**) | `T07` | Исправить `owned-tables` (`jrn_marks` и 21 модуль) и 1609 путей в `data-ownership.json` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W02` | `barrier` (seq) | `T08` | Интеграционный барьер Wave 1: GEN, manifests, contracts, scoped suites | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W03` | `source` (**parallel**) | `T09` | Добавить `student` в `resource-budgets.json` и role-level timeouts PG | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W03` | `source` (**parallel**) | `T10` | 10 expand-миграций `varchar(96)` под версионный JCS | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W03` | `source` (**parallel**) | `T11` | Вынести `ArchiveAttachments`/AI IO из `DB::transaction` + durable local-effect recovery | `gpt-6.2-astra` | `gemini-4-neon` |
| `W03` | `source` (**parallel**) | `T12` | Стабильный `activation_operation_id` (UUIDv7) + digest + `CallContext` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W03` | `source` (**parallel**) | `T13` | Разделить `SIGQUIT`/`SIGTERM`, nocopy storage initializer и параллельный rollout | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W03` | `source` (**parallel**) | `T14` | 5 PHPStan 2.3 Collectors → детерминированный `ast-facts/<service>.json` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W03` | `source` (**parallel**) | `T15` | Заменить сессионный `pg_try_advisory_lock` в AiCore consent worker на табличный lease | `gpt-6.2-astra` | `gemini-4-neon` |
| `W03` | `source` (**parallel**) | `T16` | Разорвать цикл `SchoolOrg <-> Contingent`: 4 контракта + адаптеры | `gpt-6.2-astra` | `gemini-4-neon` |
| `W04` | `barrier` (seq) | `T17` | Интеграционный барьер Wave 3: GEN, Composer locks, Compose, `ast-facts` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W05` | `source` (**parallel**) | `T18` | `out_of_order_deferrals`, fenced `attempts-1`, `max_attempts=12`, Equal Jitter | `gpt-6.2-astra` | `gemini-4-neon` |
| `W05` | `source` (**parallel**) | `T19` | RFC 8785 `JsonCanonicalizer` (`jcs-sha256-v1:`) + dual-read legacy 64-hex | `gpt-6.2-astra` | `gemini-4-neon` |
| `W05` | `source` (**parallel**) | `T20` | `TenantSqlTransaction` (`SET LOCAL` в короткой TX) + `ConnectionHygiene` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W05` | `source` (**parallel**) | `T21` | Dir-mount секретов, Student Redis sessions и Redis 7 Multi-Part AOF | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W05` | `source` (**parallel**) | `T22` | AI-owned `DETACH PARTITION CONCURRENTLY` + `FINALIZE` maintenance adapter | `gpt-6.2-astra` | `gemini-4-neon` |
| `W05` | `source` (**parallel**) | `T23` | Потоковая выдача и `X-Accel-Redirect` для `Files ServeReceipt` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W05` | `source` (**parallel**) | `T24` | Плоский CLI `tools/bin/ctx`, `context-pack --compact`, `capabilities` на `ast-facts` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W06` | `barrier` (seq) | `T25` | Интеграционный барьер Wave 5: GEN, Compose, совместимость JCS/Outbox/ctx | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W07` | `source` (**parallel**) | `T26` | SQL-функция диагностики `integration.deliveries` + сигналы producer/consumer в `/ready` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W07` | `source` (**parallel**) | `T27` | Пилот PostgreSQL RLS (`ENABLE+FORCE+InitPlan`) на `school.org_calendar_days` + `EXPLAIN` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W07` | `source` (**parallel**) | `T28` | `Edufy-Deadline-Remaining-Ms`, outbound `traceparent`, `#[\NoDiscard]`, `curl_share_init_persistent` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W07` | `source` (**parallel**) | `T29` | Конфигурируемый `FilesDisk`, `ConditionalFileWrite`, окно GC > PITR, `files:verify-recovery` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W07` | `source` (**parallel**) | `T30` | Горизонтальный Deptrac per-module + ratchet, Larastan `NoImplicitQueryBuilderCall`, ShipMonk | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W07` | `source` (**parallel**) | `T31` | Удалить legacy `svc-*/root app` из `compose.yaml`, rootless Docker, сценарный dev-contour | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W07` | `source` (**parallel**) | `T32` | Узкий per-operation impact-анализ на базе `ast-facts` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W08` | `barrier` (seq) | `T33` | Интеграционный барьер Wave 7: GEN, проверка W10, RLS EXPLAIN, readiness-каталоги | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T34` | BFF FPM limits, `memory_limit`, `cache.serializable_classes`, `TRUSTED_PROXY`, OPcache | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T35` | Бюджетирование и дедупликация наблюдений в `ai.runs.request` под 8s deadline | `gpt-6.2-astra` | `gemini-4-neon` |
| `W09` | `source` (**parallel**) | `T36` | Сквозной W3C `traceparent` через `EventEnvelopeData`, `carrier_outbox`, `FencedConsumer` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T37` | BuildKit SBOM (SPDX) + SLSA Provenance + проверка attestations | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T38` | Обязательное поле `binding_mode` в квитанциях `tools/bin/test`, `release-admit`, `release-acceptance.json` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T39` | Очистка 54 drift-вхождений в `.claude/`, обновление `.ai/guidelines/`, gate в `docs-check` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W09` | `source` (**parallel**) | `T40` | Блокирующий `oasdiff` N/N-1 breaking-change gate в `tools/bin/gate` и CI | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W10` | `barrier` (seq) | `T41` | Интеграционный барьер Wave 9: GEN, Compose (14 HTTP), `AGENTS`/`CLAUDE`, release receipts | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W11` | `source` (**parallel**) | `T42` | Шов `ScopeDescriptor` + параметризация `TenantSqlGuard` + ratchet в `packages/*` | `gpt-6.2-astra` | `gemini-4-neon` |
| `W11` | `source` (**parallel**) | `T43` | Отдача приватной документации Identity `/documentation/` через Nginx `X-Accel-Redirect` | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W11` | `source` (**parallel**) | `T44` | Воспроизводимый benchmark harness `tools/bin/core-benchmark` (p50/p95/p99, RSS) | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W12` | `barrier` (seq) | `T45` | Интеграционный барьер Wave 11: финальная синхронизация GEN, manifests, contracts, build inputs | `gpt-6.2-sol` | `gpt-6.2-astra` |
| `W13` | `qualification` (seq) | `T46` | Финальная аварийная, производительная и релизная квалификация (`F01..F15` + full gates) | `gpt-6.2-sol` | **Double Review: `gpt-6.2-astra` + `gemini-4-neon`** |

---

## 3. Протокол параллельного исполнения, проверки и ревью

### 3.1 Предполётная проверка (до `T01`)
1. Убедись, что `plan/core-ench/` закоммичен в git, и зафиксируй `CORE_ENCH_BASE_SHA=$(git rev-parse HEAD)` в `storage/hybrid/modernization/PROGRESS.md`.
2. Проверь доступность `codex`, `agy`, `bwrap` и моделей `gpt-6.2-sol`, `gpt-6.2-astra`, `gemini-4-neon`. Если любая модель недоступна — ОСТАНОВИСЬ и сообщи пользователю (автоматический fallback на модель-автора ЗАПРЕЩЁН).

### 3.2 Параллельные волны (`Wave 1, 3, 5, 7, 9, 11`) через `git worktree`
1. Для каждой задачи `TXX` в параллельной волне создай изолированный worktree от текущего `WAVE_BASE_SHA`:
   ```bash
   git worktree add -b core-ench/TXX /tmp/edufy-wt-TXX "$WAVE_BASE_SHA"
   ```
2. Запускай до **4 исполнителей параллельно** (`max_parallel_workers = 4`), каждый строго в своём `/tmp/edufy-wt-TXX`.
3. **Важно для live-DB / Docker проверок:** если две задачи в одной волне одновременно запускают интеграционные тесты против одного и того же PostgreSQL-инстанса, запускай их `verify_commands` **последовательно** на этапе верификации супервизором (написание кода и unit-тесты идут параллельно!).
4. Для каждой завершённой задачи `TXX`:
   - Проверь diff и квитанцию:
     ```bash
     php tools/bin/plan-check --verify-diff TXX --base="$WAVE_BASE_SHA"
     php tools/bin/plan-check --verify-evidence TXX
     ```
   - Запусти независимое ревью (`executor != reviewer`).
   - После `APPROVED` влей ветку `core-ench/TXX` в основную рабочую ветку (fast-forward / clean merge без конфликтов, т.к. `write_scope` дизъюнктны) и удали worktree (`git worktree remove /tmp/edufy-wt-TXX`).
5. **Барьерная волна (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`)** стартует **только** после того, как все задачи предыдущей волны имеют `APPROVED` и влиты в рабочую ветку.

### 3.3 Точные CLI-команды запуска

#### Исполнитель (`gpt-6.2-sol` или `gpt-6.2-astra`)
```bash
codex -a never exec \
  -s workspace-write \
  -m <gpt-6.2-sol|gpt-6.2-astra> \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C <WORKDIR> \
  "<Промпт: прочитать S00, tasks/TXX-*.md, specs, соблюдать write_scope, прогнать verify_commands, записать evidence/TXX.json>" < /dev/null
```

#### Независимое ревью через `gpt-6.2-astra` (OS sandbox `-s read-only`)
```bash
codex -a never exec \
  -s read-only \
  -m gpt-6.2-astra \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C <WORKDIR> \
  "<Промпт ревьюера: проверить git diff $WAVE_BASE_SHA..HEAD против write-scopes.json, все ловушки ревьюера в TXX-*.md, evidence/TXX.json и логи storage/hybrid/modernization/TXX/>. Вердикт: APPROVED или NEEDS_FIXES со списком." < /dev/null
```

#### Независимое ревью через `gemini-4-neon` (изолированный read-only `bwrap`)
```bash
git -C <WORKDIR> archive --format=tar HEAD | (mkdir -p /tmp/review-TXX/repo && tar -xf - -C /tmp/review-TXX/repo)
cp -r <WORKDIR>/storage/hybrid/modernization/TXX /tmp/review-TXX/logs 2>/dev/null || true
git -C <WORKDIR> diff "$WAVE_BASE_SHA"..HEAD > /tmp/review-TXX/task.diff

bwrap --ro-bind /tmp/review-TXX /review --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 --tmpfs /tmp --dev /dev --proc /proc -- \
  agy -p \
    --model gemini-4-neon \
    --mode plan \
    --workspace /review/repo \
    "<Промпт ревьюера: проверить /review/task.diff против write-scopes.json, все ловушки ревьюера в TXX-*.md, evidence/TXX.json и /review/logs>. Вердикт: APPROVED или NEEDS_FIXES." < /dev/null

rm -rf /tmp/review-TXX
```

### 3.4 Эскалация
- При `NEEDS_FIXES` замечания возвращаются исполнителю, после правок заново прогоняются `verify_commands`, `plan-check --verify-diff/evidence` и ревью.
- После **2 неудачных попыток** `gpt-6.2-sol` супервизор эскалирует задачу на `gpt-6.2-astra` с автоматическим переключением ревьюера на `gemini-4-neon`.

### 3.5 Возобновление после обрыва сессии (Resume Protocol)
Если сессия оркестратора прервалась в любой момент:
1. Прочитай `storage/hybrid/modernization/PROGRESS.md` и проверь существующие `plan/core-ench/evidence/T*.json` (`status: "done"`).
2. Проверь `git status --short`, `git branch --list 'core-ench/*'` и `git worktree list` — незавершённые worktree без `APPROVED` удали или допроверь, уже влитые задачи со статусом `DONE` не перезапускай.
3. Продолжи строго с первой незавершённой задачи текущей волны по `plan/core-ench/execution.json`.

---

## 4. Готовый `/goal`-промпт для старта новой сессии (Gemini 4 Hydrogen Low / Neon)

```markdown
/goal Выполни полностью и по волнам план харденинга и модернизации ядра Edufy из `plan/core-ench/` в репозитории `/home/vostrikov/projects/edufy` (46 задач `T01`..`T46`, 14 волн).

### Твоя роль
Ты — супервизор-оркестратор (**Gemini 4 Hydrogen Low** / **Gemini 4 Neon**). Ты НЕ пишешь продакшен-код задач руками вместо назначенных исполнителей: ты управляешь графом `plan/core-ench/execution.json`, запускаешь назначенных исполнителей (`gpt-6.2-sol` для 31 быстрой/линейной задачи и `gpt-6.2-astra` для 15 сложных задач), распараллеливаешь независимые source-волны (до 4 воркеров одновременно через `git worktree`), лично верифицируешь `plan-check` и `verify_commands`, организуешь строго независимое ревью (`executor != reviewer`: `gpt-6.2-astra` или `gemini-4-neon`), ведёшь `storage/hybrid/modernization/PROGRESS.md` и доводишь план до зелёной финальной квалификации (`T46`).

### Стартовые документы (прочитай сразу)
1. `plan/core-ench/README.md`
2. `plan/core-ench/EXECUTION-ROSTER-AND-HYDROGEN-PROMPT.md`
3. `plan/core-ench/specs/S00-execution-contract.md`
4. `plan/core-ench/execution.json`

### Предполётный протокол (до T01)
1. Проверь доступность `codex`, `agy`, `bwrap` и моделей `gpt-6.2-sol`, `gpt-6.2-astra`, `gemini-4-neon`. Если любая недоступна — ОСТАНОВИСЬ и сообщи пользователю (саморевью запрещено).
2. Зафиксируй `CORE_ENCH_BASE_SHA=$(git rev-parse HEAD)` в `storage/hybrid/modernization/PROGRESS.md` и создай рабочую ветку `core-ench/main` (если ещё не создана).

### Цикл исполнения по волнам (`W00` → `W13`)
1. **Последовательные волны (`W00` `T01`, барьеры `T08`/`T17`/`T25`/`T33`/`T41`/`T45`, квалификация `T46`):** запускай строго по одной задаче на рабочей ветке.
2. **Параллельные волны (`W01`, `W03`, `W05`, `W07`, `W09`, `W11`):**
   - Для каждой задачи `TXX` создавай отдельный `git worktree add -b core-ench/TXX /tmp/edufy-wt-TXX "$WAVE_BASE_SHA"`.
   - Запускай до **4 воркеров параллельно** через `codex -a never exec -s workspace-write -m <executor> -c 'model_reasoning_effort="high"' --ephemeral -C /tmp/edufy-wt-TXX ...` (модель берётся строго из `execution.json` → `executor`).
   - В промпте исполнителю передавай: маршрут чтения (`S00` → `tasks/TXX-*.md` → `specs` → `read_scope`), запрет на выход за `write_scope` и на правку `GEN`-файлов, требование записать валидный `plan/core-ench/evidence/TXX.json` и логи в `storage/hybrid/modernization/TXX/`.
   - **Верификация:** после завершения воркера лично проверь `php tools/bin/plan-check --verify-diff TXX --base="$WAVE_BASE_SHA"`, `php tools/bin/plan-check --verify-evidence TXX` и прогони `verify_commands` (для live-DB/Docker команд — последовательно, чтобы не было гонок за общую БД).
   - **Независимое ревью (`executor != reviewer`):**
     - если автор `gpt-6.2-sol` → ревьюер `gpt-6.2-astra` (`codex -a never exec -s read-only -m gpt-6.2-astra ...`);
     - если автор `gpt-6.2-astra` → ревьюер `gemini-4-neon` (строго через `bwrap --ro-bind` + `agy -p --model gemini-4-neon --mode plan`);
     - для `T46` — **Double Review** (`gpt-6.2-astra` + `gemini-4-neon`).
   - При `NEEDS_FIXES` верни замечания исполнителю и повтори верификацию + ревью. После 2 неудач `gpt-6.2-sol` эскалируй на `gpt-6.2-astra` с ревьюером `gemini-4-neon`.
   - После `APPROVED` влей `core-ench/TXX` в рабочую ветку, удали worktree и обнови `storage/hybrid/modernization/PROGRESS.md`.
3. **Барьерные задачи (`T08`, `T17`, `T25`, `T33`, `T41`, `T45`):** запускай только после того, как все задачи предыдущей волны влиты и имеют `APPROVED`. В барьере запрещено тихо чинить бизнес-баги — при дефекте барьер ставит `blocked` с указанием задачи-владельца.

### Незыблемые правила
- Никогда не запускай `php artisan test` из корня — только `tools/bin/suite`, `php tools/bin/test`, `php tools/tests/...`, `bash tools/tests/...`.
- Никогда не принимай `skipped`/`not-run` за `pass` в `evidence/TXX.json`.
- Все логи складывай строго в `storage/hybrid/modernization/TXX/`.
- Сохраняй несвязанные файлы в рабочем дереве нетронутыми.

### Критерий завершения
1. Все 46 задач (`T01`..`T46`) имеют статус `DONE` в `storage/hybrid/modernization/PROGRESS.md` и валидные квитанции `plan/core-ench/evidence/T01.json`..`T46.json`.
2. `php tools/bin/plan-check --all` проходит с `exit 0`.
3. `T46` (финальная аварийная, производительная и релизная квалификация `F01..F15` + full gates) прошла полностью и получила **Double Review** (`gpt-6.2-astra` + `gemini-4-neon`).
```
