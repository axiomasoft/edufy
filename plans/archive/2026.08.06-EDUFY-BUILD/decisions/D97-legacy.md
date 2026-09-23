---
id: D97
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Контракт регистрации агента — код; autonomy — ключ `set_` с платформенным минимумом.** `AiCore\Contracts\AgentRegistry::register(AgentDefinition)` становится единственным источником определения агента (код, автономия-минимум, side-effect, `confirm_required`, capability-слаг, entitlement-slug, контур, допустимые subject-типы); строка `ai_agents` — идемпотентная производная реестра, рассинхрон краснит arch-тест в обе стороны. Autonomy живёт ключом `ai.agent_autonomy.<code>` с `constraints.platform_minimum` = канонная автономия агента; hard-floor агенты (`homework_check`/`moderation`/`crisis`/`report_dictation`/`tutor`) структурно неослабляемы, configurable-кандидаты школа может только ужесточить. **Consequences:** решение идёт против ЯВНОГО отрицательного вердикта канона («autonomy остаётся полем платформенного реестра», DP-06 §4.2 / реестр §4) — расхождение фиксируется в Completion Notes P8.2 и уходит долгом P0.15; по существу вердикт не нарушен: развилка не создаётся, создаётся механизм, где hard-floor доказуем машинно, а не соглашением. Гейт: вердикт P0.9 по F-56 сильнее — назвал иную форму, исполняется он

## Почему

F-56 `PLAUSIBLE`, дословный сценарий отказа: «новый агент требует пять правок в четырёх чужих модулях; рассинхрон даёт рантайм-падение, а не ошибку сборки». Механизм `platform_minimum` уже реализован P1.4 — новых сущностей решение не вводит. RAG:— (repo-grounded: `findings/P8-canon-w7-ai-core-recon.md` §C/§I (F-56)/§K H-3; `phases/P1.md` item P1.4 блок B)
