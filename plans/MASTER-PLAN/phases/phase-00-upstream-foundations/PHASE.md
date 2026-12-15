# Phase 00 — Фундамент апстрим-пакетов (4 независимых потока)

> **Цель фазы:** зафиксировать замороженные контракты (`examples/schemas/*`, `examples/golden-vectors/*`, `upstreams.lock.json`) и реализовать базовые слои в каждом апстрим-репозитории без перекрёстных циклических зависимостей.
> **Параллелизм:** 4 независимых репозитория могут выполняться параллельно (`P0.1` → `P0.2` в `agentools`; `P0.3` в `chatom`; `P0.4` в `loqum`; `P0.5` → `P0.6` в `billium-rust`; `P0.7` в `aifina` → `P0.8` в `flexcrm`).
> **Быстрые гейты (Stage 1 < 30 с):** только компиляция, статический анализ, unit-тесты и микро-страховки `F1`/`F2`/`F3`. Никаких Docker/PG19/LiveKit/213-векторных прогонов (они вынесены в Фазу 05).

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P0.1` | A | `packages/agentools` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `—` | `agentools.core.v1`, `agentools.canon.v1` |
| `P0.2` | A | `packages/agentools` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `P0.1` | `agentools.sqlite4.v1`, `agentools.ports.v1` |
| `P0.3` | A | `packages/chatom` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P0.2` | `chatom.history_source.v1` |
| `P0.4` | D | `packages/loqum` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `—` | `loqum.voice_v1` |
| `P0.5` | C | `packages/billium-rust` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `—` | `billium.multiseller.v2`, `billium.host_tasks.v1` |
| `P0.6` | C | `packages/billium-rust` | `codex/gpt-6.3-astra (high)` | `agy/gemini-4-neon-high (:ro)` | `P0.5` | `billium.laravel.v2`, `billium.import_39cf.v1` |
| `P0.7` | B | `aifina` | `codex/gpt-6.3-astra (medium)` | `agy/gemini-4-neon-high (:ro)` | `—` | `aifina.f01_output_schema.v1` |
| `P0.8` | B | `flexcrm` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P0.7` | `flexcrm.f01_lock.v1` |
