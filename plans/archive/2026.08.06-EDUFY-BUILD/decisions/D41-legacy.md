---
id: D41
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Носитель заданий `lsn_assignments` создаётся фазой P4 в минимальной целевой редакции.** Таблица снесена greenfield'ом (D1/D19), а §6 канона числит её «additive» — ложная посылка того же класса, что F-66. В отличие от `edu_*` фазы P3 (D34) владелец назван картой поимённо (`Journal`, `19_MODULE_MAP` §1: «`lsn_assignments` (as-is ДЗ-ветка)»), поэтому гейта владения нет. Создаются as-is-колонки + additive канона (`class_session_id`, `due_visible_to_parent`) + `study_group_id?` под CHECK «ровно одно из класс/группа/ученик» (D35); колонки `material_id`/`textbook_page_id`/`course_step_id` **не создаются вовсе** — их волну назначает P0.15 (паттерн отложенных колонок D25). **Consequences:** ДЗ в MVP нельзя привязать к материалу, странице учебника или шагу курса — ограничение названо явно и попадает во вход P0.15; встречное обязательство (волна `edu_`/`lib_`/`crs_` добавляет колонки и FK) обязано быть в Completion Notes P4.1 и в `handoff.Remaining`, иначе долг не виден с доски

## Почему

Создать колонки «про запас» без целевых таблиц значило бы завести мёртвые указатели, которые нечем проверить (класс дефекта «носитель есть, enforcement'а нет», ср. D30); перенести as-is-определение буквально — получить миграцию, падающую на несуществующих FK. RAG:— (repo-grounded: `findings/P4-canon-w3-journal-recon.md` §C/§H.1; `docs/03_Dev/Database_Schema (Edufy).md` §1/§2/§6; `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` §1)
