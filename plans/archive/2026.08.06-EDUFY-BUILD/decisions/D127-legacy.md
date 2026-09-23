---
id: D127
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Карта модулей неполна для витрины и read-models: рёбра `Analytics → {AiCore, Moderation, Showcase, Billing}` и `Showcase → Contingent` не объявлены. Ребро объявляет ВЛАДЕЛЕЦ карты — P0.9; без вердикта P10.6 и P10.7 ЭСКАЛИРУЮТ** (`plan-protocol` §10, «rule conflict»), «обойти линтер исключением в конфиге» — запрещённый shortcut

## Почему

`19_MODULE_MAP` §1 объявляет зависимости `Analytics` как `Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring`, а `Showcase` — как `Platform, Identity, SchoolOrg, Social, Files`; между тем `jrn_parent_digest` несёт ФИЗИЧЕСКИЕ FK на `ai_lesson_summaries`/`ai_recommendations`, спецификация витрин перечисляет источниками `mod_reports`/`pub_enrollment_requests`/`bil_credit_entries`, а активация заявки требует вызова `Contingent`. Ruleset deptrac фазы P1.3 покраснеет на необъявленном ребре. Приём — D34/D75/D101 (владение назначает карта, не исполнитель). RAG:— (repo-grounded: `findings/P10-canon-w5-w6-w9-recon.md` §H.1/§H.3/§J H-4; `research/04-p1-greenfield-and-skeleton.md` реестр модулей)
