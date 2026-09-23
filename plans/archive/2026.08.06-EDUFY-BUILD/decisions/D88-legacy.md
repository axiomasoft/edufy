---
id: D88
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Материализация занятий секции — собственный материализатор в `Modules/Clubs`, но контракт поведения P3.3 дословно:** идемпотентность, planned-only перезапись (`held`/`cancelled` неприкосновенны), точечное занятие `schedule_id = NULL`; окно — существующий ключ `sch.materialization_horizon_days` через `SettingsPort` (свой НЕ заводится, DP-11 §2); школьный календарь применяется ТОЛЬКО при `follow_school_calendar = true` И заданном `school_id`, для внешкольной секции не применяется вообще

## Почему

Инв. 88 задаёт паттерн («тот же идемпотентный, что `jrn_class_sessions`»), а не таблицу; обращений к `Modules/Timetable` нет — читается ключ, не чужая таблица (правило карты §3 п. 2). RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §D.1/§A.3 сц.4; `phases/P3.md` item P3.3)
