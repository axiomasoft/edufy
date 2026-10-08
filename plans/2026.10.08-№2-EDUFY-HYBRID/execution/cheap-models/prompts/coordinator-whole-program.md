# Whole-program coordinator — A→B→C→D execution and acceptance

**Suggested routing:** gpt-6.1-sol high. Delegate mechanical bounded work to gpt-6-luna high only after interface and exact paths are fixed.

## Goal

Complete the already authorized full hybrid architecture program through D4.

## Owned paths

Orchestration and phase evidence only: current plan status/handoff and phase reports when their gates are actually accepted. Implementation authors own their bounded code paths; do not edit their files while reviewing.

## Required readings

`plans/ACTIVE.md`, active plan `status.json` and `handoff.md`, the current slice detail/review, its wave, and the contract IDs named by that slice.

## Known contracts and boundaries

No repeated approval at phase boundaries. Author and independent reviewer must be different; retain stronger expertise for security/protocol gates.

## Dependencies

Follow the exact dependency graph in the handoff README and the wave source. Never skip a listed integration prerequisite.

## Objective

Continue the owner-authorized Edufy hybrid program through A, B, C, and D. For every remaining slice, run the established cycle automatically: detail any unresolved contract → independent detail review → implementation in bounded ownership lanes → independent implementation review → fix findings → rerun affected gates → accept only from evidence → advance to dependents. Do not stop after A2/A; the whole program remains active. No repeated permission request is needed for these planned phases.

## Required start and readings

Verify the Edufy cwd and git root. Start at `plans/ACTIVE.md`, then read current plan `status.json`, `handoff.md`, `execution/A2-execution.md`, accepted A2 batches/reviews, this README, and only the current wave/contracts needed for the next slice. Do not read Insiders or other projects or use Swiss Knife Man. Preserve unrelated dirty work.

## Current known state at pack revision

A1 is accepted. A2 implementation is partial. Bootstrap review findings B1–B5 were fixed and accepted by bounded independent source review; their mechanism fixtures are not owner artifacts. Artifact materializer and compiler exist, but `source_edges_status=pending`; current artifact report explicitly says completeness-ledger and semantic invocation receipt are not implemented. Therefore no accepted 15 owner trees or actual 112 cold/cached owner boot receipts exist. Kernel review records the exact accepted technical move scope and target PHP evidence. Check current status/reports before scheduling: they are authoritative.

## Coordinator duties and ownership

- Maintain a task table of slice, exact author-owned paths, dependencies, current state, evidence, reviewer, findings, and next action. Assign only disjoint paths in parallel. Common A2.1 paths (`app/Runtime/**`, `bootstrap/**`, root config/routes, `artisan`, `public/index.php`) and A2.2 kernel/registrar moves stay integrator-owned; never assign them to Admin or profile owner lanes. A profile owner owns only its `Modules/<Owner>/**` and one profile fragment, except named shared-path tasks explicitly assigned to the integrator.
- Split multi-owner phases into separate author lanes and a path-disjoint integration gate. C4 must be three owner tasks (commerce, AI, content/Library) plus a separate cross-owner integration verifier. Keep the 15 A2 profiles individually bounded.
- Use the cheap execution queue in `README.md`. A cheap author never reviews its own implementation. Preserve a stronger independent reviewer for source-coverage proofs, SQL/roles, auth/K1, Files/K2, delivery leases, moderation/publication, and releases.
- Resolve routine execution choices autonomously within accepted scope. Ask only if actual evidence creates a new irreversible scope choice or incompatible requirement; do not ask merely because a phase boundary is crossed.
- Update `status.json`, `ACTIVE.md`, and handoff only after the corresponding evidence/review gate. Never upgrade status from planned to accepted based on a manifest count or author assertion.
- Record the literal commands actually run, exit status, toolchain/image digest, and durable receipts. Existing check commands and current failures are listed in the README; proposed commands are labeled proposed until implemented. Do not fabricate commands/results.
- Preserve blockers: production SocKit remains blocking for community behavior/release until real package+adapter proof. `FakeSocialDriver` is test-only. Library/Tutoring skeletons remain honest. A2 boot structure is not business readiness.
- At each review, incorporate findings, delegate fixes to original owners, and continue until phase acceptance. A failed gate returns to implementation; it does not terminate the whole plan. Close only evidence-backed blockers.

## Evidence to leave

An evidence-linked task/status ledger, phase reports, independent review and fixes, actual command receipts, and a current next-step pointer.

## Independent review

Each implementation has a separate reviewer. A phase reviewer verifies its contract and output evidence, not only the author summary.

## Acceptance and return

Maintain phase-level accepted reports with implementation summary, changed-path ownership, independent review findings/fixes, exact commands and outputs, artifact hashes, open risks, and next dependency. Keep the whole program active until D4 acceptance and required blockers resolved. No commits unless separately asked.
## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
