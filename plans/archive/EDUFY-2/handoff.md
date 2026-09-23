# HANDOFF — 2026-07-11 — after P7.2

**Next:** план закрыт. Все 8 фаз (P0–P7) терминальны 🟢 — волна EDUFY-2 сдана целиком.
Следующий шаг — вне протокола, решает владелец: `/task:plan-close archive EDUFY-2`
(перенос в `plans/archive/`, миграция `root/` → `~/projects/edufy/docs/`) либо точечный
реопен P6.2/P6.3 по открытому обязательству F-1 (см. Open risks) до архивации.

**Done:** Фаза P7 закрыта (2/2 🟢) — финал волны. P7.1: единственный сквозной cross-audit
артефактов P1–P6 (8 измерений (а)–(з), покрытие inbox 23/23, вердикт `VERDICT: ATTENTION`
— 0 blocker · 1 major F-1 · 0 minor), отчёт `findings/P7-cross-audit.md` (коммит
`c531049`). P7.2: ревизия in-place `root/30_roadmap/01_IMPL_ROADMAP.md` (коммит
`2255c56`) и `02_CHILD_PLANS.md` + перекладка OQ-2/3/4 в `open-questions.md` (коммит
`33ce511`) — 8 планов-потомков волны, carried-forward EDUFY-CORE дословно, физические
папки потомков не созданы (D3). `plan.md`: Status Board P7 → 2/2 🟢, Meta Status →
🟢 Done, `plans/ACTIVE.md` сброшен на «—» (все 8 фаз плана терминальны).

**Remaining:** F-1 [major, P7.1] — открытое обязательство, решение владельца: safety-
инварианты DP-04 25–30 в owner-review реестре P6 §5 цитируют D14-мёртвые таблицы
`msg_*` без переформулировки на новые носители (`chatom_messages`+`msg_moderation_records`
/ `msg_held_messages`+`mod_reports` / `chatom_members`). Design-only контекст → не
blocker, не блокирует закрытие плана. Два пути исполнения зафиксированы в реестре
`02_CHILD_PLANS.md` §7 п.7: точечный реопен P6.2/P6.3 (🟢→🟡 + Version bump + новый D#
supersedes) ИЛИ перенос в W1-слой инвариант-тестов потомка EDUFY-COMMS через
enforcement-реестр D10.

**Sources of truth:** 05-Projects/01-Products/Edufy/plans/EDUFY-2/plan.md (Meta, Status Board, Update Log) ·
05-Projects/01-Products/Edufy/plans/EDUFY-2/phases/P7.md (Phase Status, Completion Notes, Phase Handoff) ·
05-Projects/01-Products/Edufy/plans/EDUFY-2/findings/P7-cross-audit.md · 05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md
· 05-Projects/01-Products/Edufy/plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md · 05-Projects/01-Products/Edufy/plans/EDUFY-2/open-questions.md.

**Open risks:** F-1 [major] не исполнен (см. Remaining) — не блокирует, но переживает
план в архив как открытое обязательство; переносить в handoff архивированного плана при
`plan-close archive`. Прочих открытых рисков нет — все эскалации волны (P1.2/D5-R,
P4.4, P5.2, P6.4/D16→D17) разрешены владельцем или снятыми блокировками, трасса — в
Decision Log plan.md §5.

**Workarounds/Deferred/Open questions:**
- workarounds: —
- deferred: F-1 (см. Remaining); юр-финализация EducationForm — за P7 юр-пакетом
  (назначена потомку через OQ-3/OQ-4); реализация partial-unique индексов (инв.
  75/85/92) — W1 планов-потомков.
- open_questions: —
