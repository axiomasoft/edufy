---
id: D191
date: 2026-08-07
status: superseded
item: ''
items: []
supersedes: []
superseded_by: D236
---
## Решение

**Батч B3 (P1.2 + P1.3) распущен; оба item'а — solo.** Критерий слияния в батч (`plan-protocol` §9) требует совместимых `Model/effort` И `Exec`: P1.2 — `implementation/medium` / `plan-exec`, P1.3 — `implementation/high` / `manual`, совместимости нет ни по одной оси. Порядок «P1.2 затем P1.3» сохраняется как последовательность двух сессий, а не одна сессия. **Consequences:** отменяет батчинг, объявленный при сборке roadmap — платим одной дополнительной сессией на фазе P1; альтернатива (поднять P1.2 до `implementation/high` ради батча) означала бы over-provisioning прескриптивного скаффолда, что Tier policy §9 прямо называет дефектом плана. Батчи **B-GOV** и **B-MKT** сохранены: там все items `manual` (совместимы по `Exec`), а смешение тиров `implementation/high` × `frontier/high` есть overshoot — он легален, но исполнитель обязан записать его строкой Known Deviations по каждому implementation-item'у батча (`plan-protocol` §6 «процессное отклонение»)

## Почему

Находка **F9 (Minor, confidence med)** аудита дизайна 2026-08-07: таблица `roadmap.md`:54 давала P1.2 → `plan-exec`/`implementation/medium`, а launch-block того же документа (:171) запускал `run-items: task:plan-run … P1.2 P1.3` под шапкой `implementation/high` — два утверждения одного файла расходились, и оба расходились с §3 Routing. RAG:— (repo-grounded: `plan-protocol` §9 «Subphase batching»; `roadmap.md`:54, :171)
