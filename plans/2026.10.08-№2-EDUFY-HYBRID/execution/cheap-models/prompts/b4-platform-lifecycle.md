# B4 — Platform settings, audit, lifecycle

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Implement versioned settings/ancestry/floors, local durable audit with global projection, and erasure/retention with named acknowledgements. Keep FSM local. Finish technical carrier ownership/pruning without losing registrations.

## Owned paths

`Modules/Platform/**` only for Platform-owned service behavior; `packages/kernel/**` only for exact accepted technical kernel; owner carrier paths only in separately assigned task; related contracts/tests.

## Required readings

`waves/B-services.md` B4; `contracts.md` R1, E1, G1, O1; A2 kernel review and ownership manifests.

## Known contracts and boundaries

Required floor cannot be weakened locally; stale required policy blocks sensitive command; erasure completion requires every named owner ack; local audit survives Platform outage; lifecycle commands idempotent and scoped; process kernel contains no copied domain settings/audit/auth rules.

## Dependencies

A2/A5 and B1/B2. B/C owner carrier integration; D2 verifies all carriers.

## Acceptance

Test policy floor/version/cache, retry/delete idempotency, missing owner blocks complete, Platform down preserves local audit, all carriers remain registered. Discover real scoped tests; report literal commands only.

## Evidence to leave

Versioned policy/lifecycle tests and carrier inventory/trace; fault/retry receipts.

## Independent review

Strong independent protocol and authorization review of stale policy, owner ack semantics and carrier completeness.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
