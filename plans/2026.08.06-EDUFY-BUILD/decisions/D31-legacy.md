---
id: D31
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Исправление §3 Routing по item'у P1.3:** `Exec` `plan-exec` → `manual`. Строка была внутренне противоречивой: при `effort = high` деривация SKILL §9 даёт `manual`, а `Exec = plan-exec` — «обратное направление», которое сам SKILL называет дефектом плана; `plan-exec` остановился бы на нём с `ROUTING-INCONSISTENT`. Тело фазы P1 не трогается — правка только в §3. **Consequences:** P1.3 исполняется вручную под предписанным `implementation/high` (либо через `task:plan-run` с проверкой фактического маршрута), а не одной командой `plan-exec`; альтернатива (понизить effort до medium) противоречила бы обоснованию строки — 42 слоя и негатив-проверка каждого гейта

## Почему

Дефект внесён дизайн-заходом 1 прогона 2 и обнаружен при построчной сверке Routing этой фазы. Оставить его = гарантированный стоп на исполнении. RAG:— (repo-grounded: скилл `plan-protocol` §9 «Exec derivation» и «Routing gate»; `plan.md` §3 строка P1.3)
