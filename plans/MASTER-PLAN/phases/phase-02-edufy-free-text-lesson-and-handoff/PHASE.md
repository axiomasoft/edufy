# Phase 02 — Бесплатный текстовый урок Edufy (`AiCore` + `Messenger/Chatom` + `Handoff/Crisis`)

> **Цель фазы:** закрыть критический путь №1 (`Lane A` — `EDUFY-TUTOR-LAB` L0–L2) в репозитории `edufy` БЕЗ ожидания Billium, Loqum или AiFina/FlexCRM: офлайн-обновление пинов `.private/*`, прямой Chatom-мост (отказ от SHA-оверлеев), реальные адаптеры `AiCore` + порт `PaymentGuardPort` (`UnmeteredPaymentGuard`), устойчивый PostgreSQL `LearningHumanHandoff`, изолированный `Crisis` SLA и стенд `Tutor Lab`.
> **Быстрые гейты (Stage 1 < 30 с):** `php -l`, `workspace check`, `F3` SQL lint, `F4` DI-загрузка без БД + unit-тесты. На выходе `P2.4` допускается **один** фазовый `<= 2 мин` PG-smoke (S01). Полные мультисервисные PG19-сьюты `S01–S18` вынесены в Фазу 05 (`P5.2`).

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P2.1` | A | `edufy` | `agy/gemini-4-neon-medium` | `codex/gpt-6.3-astra (medium, :ro)` | `P0.2, P0.3, P1.2` | `edufy.messenger_chatom_direct.v1` |
| `P2.2` | A | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P2.1` | `edufy.aicore_real_text.v1`, `edufy.payment_guard_port.v1` |
| `P2.3` | A | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P2.2` | `edufy.handoff_pg_and_crisis.v1` |
| `P2.4` | A | `edufy` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.3-astra (medium, :ro)` | `P2.3` | `edufy.tutor_lab_l0_l2.v1` |
