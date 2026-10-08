# C4d — Commerce/AI/Content integration gate

**Suggested routing:** gpt-6.1-sol high for code; gpt-6-luna high only for mechanical work after contracts are fixed.

## Goal

Verify the W1 workflow across separately owned commerce, AiCore, and Content without changing their implementation: AI intent → Commerce reserve → durable execution → meter/capture-or-release → Content entitlement/publication, including uncertain outcomes.

## Owned paths

`tests/Architecture/Runtime/Integration/C4/**`, `plans/2026.10.08-№2-EDUFY-HYBRID/execution/C4-integration-report.md`, and `plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/C4/integration/**` only. No `Modules/**`, manifests, common runtime, or service implementation paths.

## Required readings

`waves/C-domains.md` C4; `contracts.md` W1, E1, O1/O2, R1/K2; owner A2 receipts and A1 link ledger.

## Known contracts and boundaries

Commerce alone owns the ledger; AI never blindly repeats uncertain LLM work; results do not escape before confirmed entitlement/capture; publication waits for actual C5 moderation and immutable content revision. Do not claim distributed ACID or exactly-once semantics.

## Dependencies

Requires accepted C4a–C4c owner contracts/implementations, B1 delivery, B2 principal when needed, B3 Files, B4 when needed, and real C5 moderation for publication. Component probes can be prepared earlier; integration acceptance waits for these dependencies.

## Acceptance

Inject crash/replay, lost capture reply, expiry, uncertain LLM, moderation timeout/stale result, Files failure, and publication failure; show compensation/reconciliation state. Run only after dependencies are accepted and use the current integration runner; report its literal command.

## Evidence to leave

Cross-owner workflow trace, fault/reconciliation receipts, exact runner/toolchain output, and explicit residual uncertainty.

## Independent review

Strong independent end-to-end protocol review across the separate owners; verify no path overlap with C4a–C4c.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
