---
id: D50
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**`notifications` создаётся ЦЕЛЕВЫМ столбцовым определением этой фазой.** Канон пишет к ней additive-колонку `delivered_in_digest` и нормирует инв. 58, но столбцового определения не даёт нигде, в реестре §1 её нет, а в `database/migrations/` — 0 файлов: пометка «(as-is Laravel morphs)» ложна, класс дефекта тот же, что F-66/D34/D41. Создаётся: uuid v7 PK, `type`, `uuidMorphs(notifiable)`, `data jsonb`, `read_at?`, `delivered_in_digest`, **`category str(30)`** и **`school_id? → org_schools`**, полные `timestamps`; партиционирование по `created_at` и partial-index F-8 — первичной миграцией. **Consequences:** две колонки сверх буквы канона — `category` (без неё partial-index и разрез retention читают `jsonb`, то есть неисполнимы) и `school_id` (без неё модель выпадает из arch-теста инв. 7 — приём D37/D42); расхождение фиксируется в Completion Notes P5.2 и уходит долгом в P0.15; если вердикт P0.4 предписал иной состав — исполняется он

## Почему

Без целевого определения item «создать `notifications`» не имеет предмета: additive-дельта к несуществующей таблице неисполнима. RAG:— (repo-grounded: `findings/P5-canon-w4-files-notifications-recon.md` §J-3; `findings/canon-revision-audit.md` F-7/F-8; `docs/03_Dev/Database_Schema (Edufy).md` §2/§3.9)
