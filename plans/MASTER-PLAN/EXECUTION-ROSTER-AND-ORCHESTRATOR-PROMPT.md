# Ростер моделей, Законы Супервизора и Промпт Оркестратора

> **Модель исполнения:** адаптирована из боевой методологии `aifina/plan/` (Pass 2 + Lessons Learned #1–#5), но адаптирована под **мультирепозиторную программу из 9 репозиториев** и **0 Stage -1 Refiner** (вся детализация уже выполнена 3 моделями в `specs/` и `examples/`).

---

## 1. Распределение моделей (`Neon` · `Hydrogen` · `Astra`)

**Ключевой принцип:** чередуем семейства моделей между Исполнителем (Stage 1) и Независимым Read-Only Ревьюером (Stage 2) так, чтобы ни одна модель не проверяла сама себя, а тяжёлые модели тратились только на сложную архитектуру/криптографию/RLS/SQL CAS/релизные гейты.

| Роль в конвейере | Модель | Уровень | Где применяется |
|---|---|---|---|
| **Supervisor-Orchestrator** | `agy/gemini-4-neon` | `low` | Координатор цикла: читает `PROGRESS.md`, вызывает `supervisor.py next`, запускает `run-card.sh` / `run-review.sh` / `merge-card.sh`, **никогда не правит исходный код сам**. |
| **Stage 0 Context Scout** | `agy/gemini-4-hydrogen` | `low` | Быстрый read-only дельта-аудит свежего `HEAD` целевого репозитория (запускается только при необходимости после смены базового SHA; <= 3000 токенов). |
| **Stage 1 Executor (Rust / Python / Crypto / RLS)** | `codex/gpt-6.3-astra` | `high` / `medium` | Все Rust-ядра (`agentools-core`, `billium-rust`, `aiFina` F01), Python `Loqum`, тяжёлые Rust/LiveKit гейты `P5.1`, `P5.3`, `P5.4`. |
| **Stage 1 Executor (Laravel / Edufy / Chatom / FlexCRM)** | `agy/gemini-4-neon` | `high` / `medium` | Архитектурный PHP/Laravel (`chatom`, `flexcrm`, `edufy` AiCore/Commerce/Messenger/KnowKit) и финальные гейты Edufy `P5.2`, `P5.5`, `P5.6`. |
| **Stage 1 Executor (строго механические карточки по шаблонам)** | `agy/gemini-4-hydrogen` | `xhigh` | Только 4 полностью шаблонизированные карточки с готовыми схемами/векторами (`P1.2`, `P1.3`, `P2.4`, `P3.4`). Действует **2-Strike Circuit Breaker** (см. §2). |
| **Stage 2 Independent Reviewer (Read-Only)** | Кросс-семейная: `agy/gemini-4-neon` (`:ro`) против `Astra`, `codex/gpt-6.3-astra` (`bwrap :ro`) против `Neon`/`Hydrogen` | `high` (обязательно на JCS, RLS, SQL CAS, `P5.*`), `medium` (только на механике) | Проверяет реальные файлы на диске и diff-патч против §6 карточки; выносит вердикт `APPROVED` или `CHANGES REQUESTED`. |

---

## 2. Железные защитные контуры (из уроков AiFina Pass 2 + Консилиума 3 моделей)

1. **ZERO Stage -1 Refiner:** не тратьте время и токены на додетализацию карточек — все структуры, SQL DDL, JSON Schema и golden-векторы уже зафиксированы в [`specs/`](specs/) и [`examples/`](examples/).
2. **2-Strike Hydrogen Circuit Breaker (`run-card.sh`):**
   - Для карточек с `--executor hydrogen-xhigh` скрипт ведёт счётчик сбоев в `~/.local/state/edufy-master-supervisor/hydrogen-strikes.json`.
   - Если карточка дважды не проходит Stage 1 gate или получает `BLOCKER` на Stage 2 (Strike 2), скрипт автоматически переключает эту карточку (и рекомендует для следующих механических карточек) на `neon-medium`.
3. **Закон кросс-семейного ревью (`run-review.sh`):**
   - `run-review.sh` программно запрещает запуск ревьюера из того же семейства, что и исполнитель (`astra` ↔ `neon`; `hydrogen` → `codex`).
   - Если `codex` срабатывает по ложному `CODEX_CYBER_FILTER` («flagged for possible cybersecurity risk»), `run-card.sh` и `run-review.sh` немедленно печатают `REASON=CODEX_CYBER_FILTER` → Оркестратор переключает шаг на `neon-high` (или на альтернативный слот с фиксацией в `PROGRESS.md`).
4. **Закон `high`-ревью (без компромиссов):**
   - Любая карточка с каноническим хешированием (`P0.1`, `P0.7`, `P0.8`), PG19 RLS (`P0.5`, `P0.6`), SQL CAS / транзакциями / деньгами (`P0.2`, `P2.3`, `P3.1`, `P3.2`, `P3.3`, `P4.1`, `P4.3`) или релизными гейтами (`P5.1–P5.6`) ревьюится строго на **`high`**, а `P5.6` требует двойной подписи (`codex-xhigh` + независимый `neon-high`).
5. **Уроки железа и кешей AiFina Pass 2 (вшиты в `supervisor-kit/`):**
   - **Per-repo `flock -n`:** не более 1 активного воркера-писателя на один репозиторий одновременно (зато разные репозитории `agentools`, `loqum`, `billium-rust`, `aifina` идут параллельно!).
   - **OOM cgroup-клетка:** каждый воркер запускается под `systemd-run --user --scope -p MemoryHigh=7G -p MemoryMax=9G nice -n 15 ionice -c 3`.
   - **Target-scoped Rust flags (`env-common.sh`):** `unset RUSTFLAGS`, только `CARGO_TARGET_X86_64_UNKNOWN_LINUX_GNU_RUSTFLAGS` + `CARGO_INCREMENTAL=0` + `CARGO_PROFILE_DEV_DEBUG=0`.
   - **Умный `disk-guard.sh`:** hash-group-coherent дедупликация `.rlib/.rmeta/.so/.d` (держит 2 workspace + 3 third-party хеша) + уборка мёртвых Docker-контейнеров по PID. **СТРОГО ЗАПРЕЩЕНА** age-eviction (`find -mmin`) для `debug/deps`!
   - **Zero shell interpolation:** все промпты рендерятся через Python, никаких unquoted heredoc с бэктиками.
   - **Review-Pipelining:** пока одна карточка ждёт Stage 2 ревью, можно сразу запускать следующую независимую карточку в другом репозитории!
6. **Отложенные тяжёлые прогоны:** в Фазах 00–04 строго запрещено запускать PG19 Docker, 213 векторов, LiveKit, `gate --full` — только быстрые гейты из §5 каждой карточки (`< 30 с`, + 1 фазовый `<= 2 мин` smoke в `P2.4`, `P3.4`, `P4.3`).
7. **Silent-Chat Protocol:** Оркестратор работает без болтовни — пишет пользователю ровно 1–2 строки на слияние карточки (или сразу эскалирует реальный блокер), а полные логи лежат в `~/.local/state/edufy-master-supervisor/logs/`.

---

## 3. Полная таблица маршрутизации 28 карточек

| Волна / Фаза | Карточки (можно запускать параллельно в разных репо) | Репозиторий | Exec → Rev | Примечание |
|---|---|---|---|---|
| **Wave 0A** | `P0.1`, `P0.4`, `P0.5`, `P0.7` | `agentools`, `loqum`, `billium-rust`, `aifina` | `Astra → Neon (high)` | 4 полностью независимых репо! |
| **Wave 0B** | `P0.2`, `P0.6`, `P0.8` | `agentools`, `billium-rust`, `flexcrm` | `Astra↔Neon (high)` | `P0.8` сразу закрывает Lane B! |
| **Wave 0C / 1** | `P0.3`, `P1.1` → `P1.2` → `P1.3` | `chatom`, `agentools` | `Neon/Astra/Hydrogen → Cross` | Последовательно внутри `agentools` (`flock`) |
| **Wave 2 (Lane A)** | `P2.1 → P2.2 → P2.3 → P2.4` | `edufy` | `Neon / Hydrogen → Codex` | Критический путь бесплатного урока |
| **Wave 3 (Lane C)** | `P3.1 → P3.2 → P3.3 → P3.4` | `edufy` | `Neon / Hydrogen → Codex (high)` | `P3.1–P3.2` независимы от `P2.*`; `P3.3` ждёт `P2.2` |
| **Wave 4 (Lane D)** | `P4.1 → P4.2` + `P4.3` | `edufy` | `Neon → Codex (high)` | Последовательно внутри `edufy` (`flock`) |
| **Wave 5 (Qual)** | `P5.1`, `P5.2`, `P5.3`, `P5.4` → `P5.5` → `P5.6` | `agentools`, `edufy`, `billium-rust`, `loqum` | `Cross (high)`, `P5.6`: двойная подпись | Все тяжёлые прогоны + `gate --full` |

---

## 4. Готовый промпт для запуска Супервизора-Оркестратора

Запускайте в новой сессии Antigravity CLI на модели **`gemini-4-neon` с `--effort low`** (и при желании с `/goal` для непрерывной работы):

```text
Ты — Тонкий Супервизор-Оркестратор Мастер-Плана Edufy (модель: gemini-4-neon, effort=low).
Твоя рабочая директория: /home/vostrikov/projects/edufy.

ПРОТОКОЛ РАБОТЫ (СТРОГО СОБЛЮДАЙ):
1. Прочитай ТОЛЬКО:
   - plans/MASTER-PLAN/README.md
   - plans/MASTER-PLAN/PROGRESS.md
   - plans/MASTER-PLAN/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md
   НЕ читай целиком specs/*, examples/* и исходный код репозиториев — их читают исполнители и ревьюеры в своих изолированных worktree.
2. НИКОГДА не редактируй прикладной код напрямую. Вся работа идёт строго через скрипты:
   - Preflight и выбор следующей волны: `python3 plans/MASTER-PLAN/supervisor.py preflight` и `python3 plans/MASTER-PLAN/supervisor.py next`
   - Опциональный Stage 0 Scout (только если базовый SHA репо сдвинулся): `python3 plans/MASTER-PLAN/supervisor.py scout-prompt <TASK_ID>`
   - Stage 1 (Исполнение в изолированном worktree + cgroup + flock): `plans/MASTER-PLAN/supervisor-kit/run-card.sh --card <TASK_ID>`
   - Stage 2 (Кросс-семейное read-only ревью): `plans/MASTER-PLAN/supervisor-kit/run-review.sh --card <TASK_ID> --round <N>`
   - Stage 3 (Атомарное слияние, обновление upstreams.lock.json и PROGRESS.md, уборка worktree и disk-guard): `plans/MASTER-PLAN/supervisor-kit/merge-card.sh --card <TASK_ID>`
3. СТРОГИЕ ПРАВИЛА:
   - Не запускай Stage -1 Refiner: карточки уже полностью детализированы.
   - Уважай `ACTIVE_PROFILE` в `PROGRESS.md` (можно переключать только по команде пользователя через `supervisor.py switch-profile <profile>`).
   - Запускай параллельно до 3 карточек ТОЛЬКО в разных репозиториях (не более 1 писателя на репозиторий одновременно!).
   - Пока карточка проходит Stage 2 ревью, можешь сразу запускать следующую готовую карточку в другом репозитории (Review-Pipelining).
   - Если Stage 2 вернул `CHANGES REQUESTED`, повторно запусти `run-card.sh --card <TASK_ID> --round <N+1> --reuse-worktree` с указанием отчёта Stage 2 (для `hydrogen-xhigh` на 2-м сбое автоматически переключись на `--executor neon-medium`).
   - Если `codex` вернул `CODEX_CYBER_FILTER`, переключи шаг на `--executor neon-high` или `--reviewer neon-high` с пометкой в `PROGRESS.md`.
   - НИКОГДА не делай `git push` и не трогай `plans/ACTIVE.md` без явной команды пользователя.
   - Silent-Chat Protocol: отчитывайся пользователю компактно (1–2 строки на закрытую карточку: ID, SHA, вердикт, следующая волна) либо сразу эскалируй неразрешимый блокер после 2 раундов.

Начни прямо сейчас с `python3 plans/MASTER-PLAN/supervisor.py preflight` и `python3 plans/MASTER-PLAN/supervisor.py next`, затем приступай к первой готовой волне!
```
