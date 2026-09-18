# HANDOFF — 2026-09-18 — P10.7 terminal close GREEN → P10.8

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.8

| Параметр | Значение |
|:--|:--|
| Batch | solo: P10.8 |
| Model class | implementation |
| Model | inherit (Cursor Agent) |
| Thinking | high |
| Capabilities | repository skills, filesystem read/write, git, isolated testing |
| Context | P10.7 validated; invariant layer P10.8 next |
| Суть | Реализовать P10.8 (19 инвариантов коммуникаций + retention/erasure четырёх контуров). |

**Cursor invocation (owner paste):**

```
run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.8
```

**Protocol load (5 carriers, read before mutation):**

1. `plans/2026.08.06-EDUFY-BUILD/plan.md` — Routing §3 (P10.7)
2. `plans/2026.08.06-EDUFY-BUILD/phases/P10/P10.md` + `phases/P10/P10.7.md`
3. `plans/2026.08.06-EDUFY-BUILD/bundles/P10.7.json` (if absent — inputs from `phases/P10/P10.7.md`)
4. `plans/2026.08.06-EDUFY-BUILD/phases/P10/P10.7.state.md`
5. `plans/2026.08.06-EDUFY-BUILD/phases/P10/P10.6.state.md` + `artifacts/P10.6-execution/verification.md`

**Done (P10.7):** Parent digest projector (outbox, D48); school analytics daily (D-1 incremental + backfill); five source adapters; owner read contracts; Analytics Feature 11/11 GREEN. Evidence: `artifacts/P10.7-execution/verification.md`, `phases/P10/P10.7.state.md`.

**Remaining:** P10.8–P10.9; inherited global PHPStan/Deptrac → P16; 3 historical suite failures — not P10 regressions.

**Sources of truth:** `phases/P10/P10.6.md`; `artifacts/P10.6-execution/verification.md`; `research/13-p10-communications-moderation-showcase.md` §4.9.

**Open risks:** SocKit absent (OQ-25); Chatom Laravel 13 constraint (OQ-26); prod AI still blocked without LLM driver (OQ-18).

**Next-form rule:** после terminal close item печатать `**Next:** run-items: task:plan-run <PLAN-ID> Pn.m` для manual items.
