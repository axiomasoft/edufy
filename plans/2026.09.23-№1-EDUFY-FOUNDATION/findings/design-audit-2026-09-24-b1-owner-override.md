# B1 design delta review — 2026-09-24

**Scope:** owner-directed continuation of P1.1–P1.3 in the current
`gpt-6-sol/high` session. This is a bounded rebind of the design gate, not a
new independent model review of all 28 items. The prior independent audits
remain the evidence for the unchanged item scopes and dependencies:
`design-audit-2026-09-23-gpt-5.6-sol.md` and
`design-audit-2026-09-23-p0-closure-rebind.md`.

**Changed design inputs:** `plan.md` and `roadmap.md` change only B1's route
from `frontier/high` to the provider-attested `implementation/high` in
response to the owner's explicit same-session Sol instruction. The three P1
item `Files`, `Inputs` and `Required Reads` fields now delimit paths with
backticks so the runtime parses file paths and portable execution inputs
without including explanatory text. `phases/P1/P1.md` now repeats its existing
output contract in the `> **Контракт фазы P1.**` format required by the closure
generator. `handoff.md` records the same route. No P1 Scope Included,
Validation, dependency or deliverable
was removed or weakened. Other batch routes remain `frontier/high`.

At P1 closure, `P2.1.md` received the same path-delimiter repair in Inputs
and Required Reads so the next B2 bundle can be generated. Its scope and
validation are unchanged; B2 remains `frontier/high`. The handoff points to
the full adjacent B2 suffix and records `cold-start-root:capability-missing`
because the current `implementation/high` session cannot run that route.

**Checks:** `plan-lint.py ... --gate all` returned 0 errors/0 warnings;
`task_contract.compile_batch_routing` still emits 19 admissions covering 28
items and B1 exactly `P1.1,P1.2,P1.3`, manual/full,
`implementation/high`. P0 remains 3/3 GREEN. This same-session review
does not claim to be the independent audit originally required by the
roadmap; the owner's later instruction to continue here is recorded as the
exception. Item completion still needs its own evidence and terminal events.

**Result:** bounded design delta accepted for B1 under owner override.
The product work and review evidence are in `P1-language-authority.md`,
`P1-transfer-contract.md` and the scenario catalog; this report alone does
not mark any P1 item GREEN.
