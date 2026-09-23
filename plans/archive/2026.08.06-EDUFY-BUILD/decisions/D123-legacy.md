---
id: D123
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Терминал машины апелляции — `overturned` (FSM-21), а не `dismissed` (DDL §3.5).** `mod_appeals.status ∈ {submitted, under_review, upheld, overturned}`

## Почему

FSM-спека нормативна для процессов (`00_FSM_PATTERN`), а DDL транскрибировала значение с ошибкой: `dismissed` уже занят машиной жалобы (`mod_reports.status`), и одно слово в двух машинах с разным смыслом — источник тихой ошибки; ребро называется `sanctions.appeal_overturn` и его Action «атомарно fire `sanctions.revoke`». Расхождение H-2 — вход P0.15. RAG:— (repo-grounded: `findings/P10-canon-w5-w6-w9-recon.md` §J H-2/§C.4)
