# Phase 01 — Сборка стартового бота (`Rust` + `PHP`) и контрактный smoke `voice/1`

> **Цель фазы:** собрать переносимый стартовый набор бота `fractions@3` на Rust и PHP поверх 4-табличного SQLite (`synchronous=FULL`) и тонкого `ModelPort` (C4, 1 физический запрос, 0 скрытых ретраев), а также проверить нейтрального бота с `voice/1` против golden-replay fake-шлюза (без LiveKit!).
> **Быстрые гейты (Stage 1 < 30 с):** чистые unit/CLI-тесты на локальном temp SQLite и HTTP-двойнике без Docker/LiveKit.

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P1.1` | A | `packages/agentools` | `codex/gpt-6.3-astra (medium)` | `agy/gemini-4-neon-medium (:ro)` | `P0.2` | `agentools.rust_bot.v1`, `agentools.voice_client_rs.v1` |
| `P1.2` | A | `packages/agentools` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.3-astra (medium, :ro)` | `P0.2` | `agentools.php_bot.v1`, `agentools.voice_client_php.v1` |
| `P1.3` | D | `packages/agentools` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.3-astra (medium, :ro)` | `P0.4, P1.1, P1.2` | `agentools.voice_golden_smoke.v1` |
