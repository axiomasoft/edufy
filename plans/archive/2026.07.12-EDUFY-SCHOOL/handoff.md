# HANDOFF — 2026-07-12 — after P0.0

> **План поглощён `2026.08.06-EDUFY-BUILD` (D2).** Архивирован P0.1 (2026-08-07), 0 items
> исполнено. Пути ниже починены на пост-синковые (D183): нормативный канон теперь живёт
> в `docs/03_Dev/design/**`, старые vault-пути этого документа сняты.

**Next:** /task:plan-exec 2026.07.12-EDUFY-SCHOOL P0.1

| Параметр | Значение |
|:--|:--|
| Model | sonnet |
| Thinking | medium |
| Context | fresh session |
| Суть | Создать модульный скелет `Modules/<Name>` (9 модулей) + PSR-4 голое `<Name>\` + скаффолд `make:module` |

````
/task:plan-exec 2026.07.12-EDUFY-SCHOOL P0.1 — вход: plans/2026.07.12-EDUFY-SCHOOL/plan.md · phases/P0.md · docs/03_Dev/ADR/ADR-004_mega_portal_architecture.md (п.2–4,6) · docs/03_Dev/design/19_MODULE_MAP.md (§1–§3). Репо ~/projects/edufy, ветка feat/edufy-core (НЕ пересоздавать). Коммит только явными путями scope (репо несёт посторонние docs-sync файлы — НЕ git add -A).
````

**Done:** План создан (bootstrap потомка №1 EDUFY-SCHOOL волны EDUFY-2). plan.md (Meta/Context/Rules/Routing/Status Board/D1–D11), P0/P1 детализированы (8 items, 16 полей), P2–P6 — скелеты со skeleton-маркером, findings/P1-invariants-enforcement.md (RAG-выжимка инвариантов), open-questions.md (OQ-2/3/4), ACTIVE.md.
**Remaining:** P0 (4 items: скелет→enforcement→Platform set_→сид), P1 (4 items: миграции→инвариант-тесты→сервис зачисления→backfill), P2–P6 (детализация + исполнение). Первый exec — P0.1.
**Sources of truth:** plans/2026.07.12-EDUFY-SCHOOL/plan.md · phases/P0.md · findings/P1-invariants-enforcement.md · реестр волны docs/03_Dev/design/30_roadmap/02_CHILD_PLANS.md (EDUFY-SCHOOL) · БД-спека ~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md
**Open risks:** OQ-3 (конфликт согласий) — юр-пакет J5, реализация last-writer-wins готова на оба исхода; EducationForm юр-часть за юр-пакетом (D8); statecraft-пакет может быть недоступен в репо (P0.3 — временный порт-адаптер, зафиксировать). plansDirectory в .claude/settings.json пока не задан — plan-exec/lint по умолчанию ищут `plans/` (проверить при первом exec).
**Workarounds/Deferred/Open questions:**
- workarounds: —
- deferred: WD-2 секции (P6, поздний срез); координаторы переходов (P5); OneRoster-экспорт (follow-up после закрытия плана, реестр §3).
- open_questions: OQ-2 (COI-guard — owner decision) · OQ-3 (приоритет согласий — юр J5) · OQ-4 (возрастной порог самосогласия — юр J6, кросс с EDUFY-COMMS) — см. open-questions.md.
