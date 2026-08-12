---
id: D171
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Единый контур: интерактивная сессия порождает ОДНУ `ai_tasks`-запись при закрытии; канонная формула «`tutor` живёт вне `ai_tasks`-lifecycle» не исполняется.** `agent_code = tutor` для не-медиа-сессий и `tutor_realtime_media` для медиа-режимов, `subject_type = ai_session`, `subject_id = session.id`; создание прогона — в одной транзакции с закрытием сессии; гранулярность — на закрытие, НЕ на реплику (`15_REALTIME_TUTOR.md` §6 дословно). **Consequences:** бесплатно наследуются идемпотентность через слот P8.1 (повторное закрытие не создаёт дубль, инв. 40), метеринг `MeteringPort`, вызов `CreditGate` и аудит; расхождение с `Agent_Design.md` §1/§3 и DP-06 §0 фиксируется в Completion Notes P14.2 и уходит правкой канона в P0.15 (приём D5); если вердикт P0.10 сохранил двухконтурность, item P14.2 ЭСКАЛИРУЕТ, а не выбирает сторону

## Почему

Канон противоречит сам себе (WI-1): `Agent_Design.md` §1 пишет у агента `tutor` «N/A — не проходит через `ai_tasks`-lifecycle», а инв. 69 требует `ai_tasks`-запись на каждую медиа-сессию. Противоречие снимается по существу: формула «вне `ai_tasks`» была следствием двухконтурности, снятой D93. RAG:— (repo-grounded: `docs/03_Dev/Agent_Design.md` §1/§2.7/§3; `Database_Schema (Edufy).md` §9.6 инв. 69; `findings/P14-canon-realtime-voice-recon.md` §E WI-1)
