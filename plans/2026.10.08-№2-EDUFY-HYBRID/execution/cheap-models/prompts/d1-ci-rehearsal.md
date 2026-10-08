# D1 — module work and CI rehearsal

**Suggested routing:** gpt-6.1-luna high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Rehearse module-only work, contract-coordinated changes, and CI impact selection. Compare manifests with actual boot/SQL traces; unknown links fail closed. No full E2E for every local change.

## Owned paths

CI selection/impact tooling and `.github/**`; scoped tests/evidence only. Do not edit product behavior.

## Required readings

`waves/D-verification.md` D1; `testing-and-agents.md`; A5 outputs; accepted A2/A3/A4 manifests.

## Known contracts and boundaries

All 21 modules and 15 profiles have verified actual commands/results; Journal works without neighbors; Government without School bootstrap; coordinated contract changes work; zero discovery/incompatible contract cannot GREEN; unknown edge never skipped.

## Dependencies

A5 and relevant B/C.

## Acceptance

Run rehearsals including scoped/negative SQL/import, previous/current contract artifacts and parallel TEST_RUN_IDs. Use the real runner commands established by A4; no guessed invocation.

## Evidence to leave

CI impact traces, command outputs for 21/15, deliberate incompatible contract and unknown edge failures, parallel isolation receipt.

## Independent review

Independent CI/release review should validate changed-path impact completeness and nonzero discovery.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
