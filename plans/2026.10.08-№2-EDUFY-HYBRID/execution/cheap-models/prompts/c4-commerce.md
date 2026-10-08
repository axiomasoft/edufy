# C4a — Commerce owner slice

**Suggested routing:** gpt-6.1-sol high for code; gpt-6-luna high only for mechanical work after contracts are fixed.

## Goal

Implement Commerce reserve/capture/release/status, marketplace payout, entitlement verification, monetary locking/idempotency, and reconciliation. Billing and Marketplace share the commerce owner/profile; keep their local integration without copying actions.

## Owned paths

`Modules/Billing/**`, `Modules/Marketplace/**`, plus explicitly owner-specific test/contract/evidence files. No AiCore, ContentStudio, Library, or other module paths.

## Required readings

`waves/C-domains.md` C4; `contracts.md` W1, E1, O1/O2, R1/K2; owner A2 receipts and A1 link ledger.

## Known contracts and boundaries

Commerce alone owns the ledger. Every operation has a stable operation ID; retries cannot overspend or duplicate payout; uncertain replies reconcile against Commerce state. Production fake payment is forbidden.

## Dependencies

A5 and B1–B4 integration contracts; A2 commerce profile accepted. C4 owner PRs are separate. Cross-owner W1 integration follows all owner contracts.

## Acceptance

Prove concurrent reserve/overspend, payout replay, expiry race, lost capture reply, and reconciliation after crash. Component tests may use explicit contract doubles; integration acceptance uses actual services and roles.

## Evidence to leave

Owner contract tests, ledger/workflow traces, reconciliation receipts, exact commands/toolchain outputs, unresolved consumers.

## Independent review

Independent finance/SQL reviewer checks isolation, lock order, idempotency, and ledger authority.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
