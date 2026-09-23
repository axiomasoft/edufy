---
id: D95
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Payload прогона вынесен в `ai_task_payloads` 1:1** (`task_id` PK/FK, `input jsonb`, `output jsonb?`), партиционирована тем же ключом; `ai_tasks` колонок `input`/`output` НЕ несёт. **Consequences:** любой сценарий, которому нужен payload, платит join'ом — взамен `SELECT` списков прогонов перестаёт тянуть TOAST; расхождение с §3.10, где `input`/`output` объявлены колонками строки (H-7), фиксируется в Completion Notes P8.1 и уходит долгом P0.15

## Почему

Дословная директива F-9 («вынести `input`/`output` в отдельную payload-таблицу»): при мессенджерном профиле объёма (инв. 25 — прогон на каждое сообщение) jsonb в строке раздувает TOAST и делает дорогим каждый список. RAG:— (repo-grounded: `findings/canon-revision-audit.md` F-9; `docs/03_Dev/Database_Schema (Edufy).md` §3.10)
