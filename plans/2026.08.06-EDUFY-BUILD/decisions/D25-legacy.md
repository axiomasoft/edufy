---
id: D25
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Отложенные FK-колонки.** Волна создаёт только свои таблицы (§6 БД-спеки «каждая волна самодостаточна»); колонки, ссылающиеся на таблицы поздних волн, в фазе НЕ создаются и добавляются миграцией волны-владельца: `org_schools.ministry_id`/`region_id` → P13 (Government), `org_schools.program_id` → волна домена `prg_` (адресат назначает P0.15). **Consequences:** `org_schools` получает 1–2 additive-миграции в поздних фазах, и обязательство встречной стороны обязано быть названо в Completion Notes P2.1 и в `handoff.Remaining` — иначе долг не виден с доски

## Почему

Альтернатива (создать `org_ministries`/`org_regions`/`prg_programs` заранее) тянет в W1 чужие домены с их циклическими FK и владельцами-модулями, то есть ломает и границы модулей, и самодостаточность волны. RAG:— (repo-grounded: `docs/03_Dev/Database_Schema (Edufy).md` §1 `org_schools`, §6; `docs/03_Dev/design/19_MODULE_MAP.md` §1)
