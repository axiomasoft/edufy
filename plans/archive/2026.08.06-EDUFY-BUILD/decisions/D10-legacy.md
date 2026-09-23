---
id: D10
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Coupling surface (файлы/канон, трогаемые ≥2 фазами):** (1) `docs/03_Dev/Database_Schema (Edufy).md` — P0 (правит) + P2–P13 (реализуют); (2) `docs/03_Dev/Database_Schema (Edufy).md` §5 enforcement-реестр инвариантов — P0.11 + каждая волновая фаза (инвариант-тесты первым слоем, D10 EDUFY-2); (3) `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` + ADR — P0.9/P0.10/P0.14 + P1 (скелет) + все волны (границы); (4) `Modules/Platform/**` (`set_`-резолвер, шина событий, tenancy, FSM-адаптер, audit) — P1 создаёт, все волны потребляют; (5) `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md` + `02_CHILD_PLANS.md` — P0.1/P0.15 + вход детализации каждой волновой фазы; (6) `docs/03_Dev/Legal_Compliance.md` — P0.13 + P5/P10/P12/P13 (retention, консенты, ОРИ, маркировка)

## Почему

SKILL §5 «Preventive coupling-surface enumeration»: автор поздней фазы должен видеть, что его правка бьёт в раннюю, ДО того как напишет её
