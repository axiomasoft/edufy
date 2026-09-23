---
id: D87
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Темпоральный ключ `org_club_schedules` — три слоя** (приём D38): DB-ключ по форме вердикта P0.6/F-23 (`EXCLUDE USING gist` при внедрённом `btree_gist`, иначе partial unique `(club_id, weekday, starts_at) WHERE is_active = true`, а `EXCLUDE` — в Pending Work) + сервисный предикат пересечения + детектор-запрос перекрытий

## Почему

F-23/F-27 `CONFIRMED`, вердикт судей: «у `org_club_schedules` вообще нет unique, только `index(club_id, weekday)`… `EXCLUDE USING gist` не упомянут ни разу во всём каноне» — при наличии `valid_from`/`valid_to` близнец close+open защищён только прозой. RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §G.2/§B.4)
