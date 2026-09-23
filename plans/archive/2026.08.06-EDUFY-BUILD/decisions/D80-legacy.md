---
id: D80
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Родительский гейт получает СТРУКТУРНЫЙ носитель:** `org_club_members.parent_approved_by uuid? → users` + `parent_approved_at timestamptz?`; Guard `club.activate` читает их, а `set_definitions.clubs.enrollment_parent_approval` остаётся ПЕРЕКЛЮЧАТЕЛЕМ правила, не носителем факта. Предикат «несовершеннолетний» — из `Identity\Contracts`; недоступен либо дата рождения не заполнена → **fail-closed** (считать несовершеннолетним). Форма колонок — вердикт P0.12; назвал иные имена → исполняется он

## Почему

F-95 `CONFIRMED`: инв. 86 объявляет носителем тумблер, вторая ветка Guard'а («подтверждение зафиксировано») физически невыразима — при `student_self_enroll=true` ребёнок 11 лет попадает в секцию без ведома родителей. RAG:— (repo-grounded: `findings/P7-canon-wd2-clubs-recon.md` §G.4)
