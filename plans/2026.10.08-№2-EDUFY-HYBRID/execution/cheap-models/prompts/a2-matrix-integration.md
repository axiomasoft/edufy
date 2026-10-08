# A2.5 — independent owner artifact integration and 112-boot matrix

**Suggested routing:** gpt-6.1-sol high. Independent reviewer must be stronger than author and cannot reuse implementation author.

## Goal

Integrate the accepted 15 owner artifacts, package projections, process compositions, registration traces, and cache bundles; run the actual A2 matrix in separate PHP processes. Close only composition readiness for A2. Do not infer behavior/product/release readiness from boots.

## Owned paths

- `scripts/hybrid/verify-composition.py` and/or `scripts/hybrid/composition-matrix.php` (A2.5 verifier; inspect actual present files first).
- `tests/Architecture/Runtime/Matrix/**` (tests only; avoid Bootstrap/** owner files).
- A2.5-owned receipts under `storage/hybrid/A2/matrix/**`, final report `plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-matrix-report.md`, and retained proof under `plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/matrix/**`.
- Do not edit `scripts/hybrid/artifacts.py`, `composition.py`, owner modules/fragments, `app/Runtime/**`, bootstrap/root config/routes, Composer/Docker, A3 roles, or status unless coordinator explicitly reallocates a conflicting path.

## Required readings

`execution/A2-execution.md`; `execution/A2-batches-draft.md` Freeze 1, §2, §6–7; `execution/A2-artifact-draft.md`; `execution/A2-bootstrap-report.md`; `execution/A2-bootstrap-review.md` final source-coverage gate; `execution/A2-artifact-report.md`; A2 kernel review; `architecture/manifests/**`; source-coverage gate acceptance evidence.

## Known contracts and boundaries

The 56 pairs and cold/cached receipts are actual PHP process executions against materialized owner artifacts. Bootstrap fixtures and artifact tree verification are prerequisites/mechanism evidence only. No DB/Redis/neighbor response doubles may return fake business data. All expected registration arrays must be compared with actual framework traces and provenance. Current artifact `matrix` materializes trees; it does not run A2.5 boots. `verify-composition.py` is still only a proposed interface in A2 §7 until the file exists.

## Dependencies

A2.0–A2.4 and complete source closure must be accepted first. Current scripts that exist include `scripts/hybrid/catalog.py`, `composition.py`, `artifacts.py`, `composer-projection.php`, `build-runtime-caches.py`, `build-owner-artifact.py`, and Bootstrap fixtures under `tests/Architecture/Runtime/Bootstrap/`.

Freeze 1 requires exactly 56 runtime/process pairs: 11 profiles × 4 (`school`, `government`, `academy`, `content`, `moderation`, `commerce`, `ai`, `identity`, `files`, `notifications`, `platform`); `community` × 5, `public` × 3, `learning` × 2, `admin` × 2. Run cold and cached in separate PHP processes: at least 112 actual receipts. For each pair compare actual trace with the selected manifest, not expected arrays alone. Trace providers/package providers, bindings/factories, route/action/middleware provenance, command loader/scheduler/jobs/events/policies/morph/FSM/lifecycle/settings/attachments/migrations/aliases and loaded classes/included files. DB/Redis/neighbors are unavailable; traps prohibit I/O and return no fake data. Keep business readiness unavailable.

## Acceptance

- Begin with current actual source-edge/profile state. If any owner tree cannot build because source closure is pending, stop the matrix, preserve failure output, and return the exact dependency; do not mock acceptance.
- Once 15 trees materialize from an immutable accepted revision and explicit package receipt, run 56 cold + 56 cached separate PHP boots. Record revision, exact runtime/process, artifact/composition fingerprint, toolchain image digest/PHP/Laravel versions, trace digest, and process exit.
- Cold/cached semantic traces match. Actual loaded/deferred/active registration traces match manifests; skeleton profiles show expected empty structure and not business GREEN.
- Negative checks prove unknown/wrong role/revision/process, stale/swapped/missing cache bundle, sentinel caches, foreign provider/route/policy/morph/FSM, foreign class and Composer `findFile` absence, package metadata nested registration, and physical foreign source absence all fail before effect.
- Verify role-specific command/scheduler isolation and provider provenance; no database/network/neighbor calls. Community realtime may be structurally present with production SocKit capability still blocked.
- Complete independent implementation review, fix all findings, rerun only affected gates, and report A2 status no earlier than evidence warrants.

## Commands and truthful execution

Existing commands observed in source/reports: `python3 scripts/hybrid/catalog.py check`; `python3 scripts/hybrid/composition.py`; `python3 scripts/hybrid/artifacts.py check --revision <accepted-commit>`; artifact CLI has `refresh-manifest`, `snapshot-packages`, and `matrix` commands as documented in `A2-artifact-report.md`. Existing bootstrap mechanism suite runs through the documented Compose invocation in `A2-bootstrap-report.md`; it proves fixtures, not the 112 owner boots. A2 §7 proposes `python3 scripts/hybrid/verify-composition.py --all --cold --cached --artifacts <isolated-root>` and `--negatives`, but that CLI is not present at this checkpoint. Implement/verify actual interface before citing it. Do not mark any command executed unless literally run; expected source-closure failure must remain visible.

## Evidence to leave

Exactly ≥112 cold/cached receipts; 56 pair index; trace vs manifest diffs; positive/negative source/package/cache outcomes; toolchain and image digest; complete independent review, fixes, rerun receipts, and explicit composition/behavior/release states.

## Independent review

A reviewer who did not author collector, artifacts, bootstrap, kernel, owner lanes, or matrix implementation verifies all receipts and source closure. Challenge expected-vs-actual trace completeness, process isolation, proof freshness, negative physical source exclusion, and semantic cold/cache equality. Security/auth and Laravel boot expertise required.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
