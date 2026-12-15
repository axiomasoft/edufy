# Phase 03 — Платный контур Edufy (`Commerce` + `billium-rust` + `ControLLM` / `RunPaymentGuard`)

> **Цель фазы:** подключить многопродавцовый `billium-rust` к `Edufy Commerce` через расширенный `billium/laravel` v2, заменить синхронный Host SPI pull-воркером (0 deadlock PHP-FPM!), перевести `DocumentListHandlers` / `PaymentReconcileHandlers` на локальные проекции с барьером `journal_seq`, закрыть все 8 багов `RunPaymentGuard` + листового регистра `ControLLM`, и подготовить runbook прямого переноса `39cf0ef4`.
> **Независимость:** `P3.1`, `P3.2`, `P3.4` (`Commerce`) могут выполняться параллельно с Фазой 02 (`AiCore`/`Messenger`), так как не затрагивают `apps/ai`; `P3.3` (`AiCore` платный контур) ждёт `P2.2` (`PaymentGuardPort`) и `P3.2`.
> **Быстрые гейты (Stage 1 < 30 с):** `php -l`, `workspace check`, `F2`/`F3` + unit-тесты; на выходе `P3.4` — 1 фазовый `<= 2 мин` smoke. Полная репетиция cutover и shadow-diff с `a3910f44` вынесены в Фазу 05 (`P5.3`).

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P3.1` | C | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P0.6` | `edufy.commerce_billium_facade.v1` |
| `P3.2` | C | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P3.1` | `edufy.commerce_projections_and_relay.v1` |
| `P3.3` | C | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P2.2, P3.2` | `edufy.aicore_paid_guard_and_ledger.v1` |
| `P3.4` | C | `edufy` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.3-astra (high, :ro)` | `P3.2, P3.3` | `edufy.billium_cutover_tooling.v1` |
