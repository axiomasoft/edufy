---
id: D104
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Разрез контуров prescreen ↔ подтверждаемых прогонов — колонкой `ai_tasks.contour str(12)`** (`confirmable`/`prescreen`), а не отдельной таблицей: раздельные ключи retention и раздельная судьба партиций; prescreen-прогон синхронно терминален и слот НЕ занимает, поэтому инв. 40 к нему неприменим. **Consequences:** снимается H-8 (повторная модерация того же сообщения не падает на partial-unique), но появляется значение-дискриминатор, которое обязаны учитывать все будущие потребители — правило названо в контракте `AgentDefinition`; гейт: вердикт P0.4 назвал иную форму разделения — исполняется он

## Почему

Разделение отдельной ТАБЛИЦЕЙ ломает канон: `mod_reports.ai_task_id`, `msg_moderation_records.ai_task_id`, `msg_held_messages.ai_task_id`, `soc_posts.ai_task_id` ссылаются на `ai_tasks` (инв. 26/34). Директива F-9 требует разделения контуров, но формы не задаёт. RAG:— (repo-grounded: `findings/canon-revision-audit.md` F-9; `docs/03_Dev/Database_Schema (Edufy).md` §3.4/§3.5/§3.6, §5 инв. 25/26/34/40)
