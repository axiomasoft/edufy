# HANDOFF — 2026-09-13 — after P3.1

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P3.2

| Параметр | Значение |
|:--|:--|
| Batch | solo |
| Model | gpt-5.6-terra |
| Model class | implementation |
| Thinking | high |
| Context | cold-start-root: terminal successor |
| Суть | Создать четыре таблицы `sch_` поверх готовых class/group teaching recipients. |

```session-continuity-decision/v1
{"outcome":"cold-start-root","reason":"terminal-successor","evidence":["P3.1:closed-green"],"runnable":true,"schema_version":"session-continuity-decision/v1"}
```

**Native Codex command:**

```bash
codex -C /home/vostrikov/projects/edufy -m gpt-5.6-terra -c 'model_reasoning_effort="high"' -a never -s danger-full-access '$ task:plan-run 2026.08.06-EDUFY-BUILD P3.2'
```

**Done:** P3.1 🟢. SchoolOrg owns `edu_disciplines`, canonical school-scoped class groups and
`idt_class_subjects`; the reader resolves active students through the Contingent roster port. Product
commit: `7dd627e`.

**Remaining:** P3.2–P3.4 implement the `sch_` schema, materialization and schedule invariants.
P4 must add the `idt_class_subjects.scale_id → jrn_grade_scales` foreign key after its target table exists.

**Sources of truth:** `phases/P3/P3.1.state.md` · `phases/P3/P3.2.md` ·
`artifacts/P3.1-validation/report.md` · `decisions/D240-p3-1-canonical-group-carrier.md`.

**Open risks:** P3.2–P3.3 must use canonical `group_id`, not the superseded
`study_group_id`; no group-disjointness constraint is introduced (P0.8/DP-02).

**Workarounds/Deferred/Open questions:** Deferred: the `scale_id` foreign key belongs to P4. No
workarounds or open questions.
