# B1 — reliable delivery and local atomicity

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Implement E1 owner outbox/inbox/audit and PostgreSQL transport catalog with pinned recipient set, per-consumer deliveries, retry/lease/DLQ, and fenced effects. Reuse existing InboxDeduplicator atomicity where valid; update INV-119 with implementation. Registry loads only local handlers.

## Owned paths

Platform-owned transport plus each carrier owner’s outbox/inbox/audit paths and migrations; `architecture/manifests/**` delivery catalog; scoped delivery tests. Do not edit unrelated producer business logic.

## Required readings

`waves/B-services.md` B1; `contracts.md` E1, O1 and relevant R2; A1 data/links; A3 role manifest.

## Known contracts and boundaries

Outbox shares business transaction; fixed recipients survive subscriber changes; unique producer/event and event/consumer deliveries; own retry only; unknown version retained in quarantine; consumer checks current lease/fence before effect; inbox/effect rollback together; external intent is distinct from completion.

## Dependencies

A3–A5 accepted; B2 supplies principal protocol for authenticated consumers. Build against component doubles, integration needs real PG roles.

## Acceptance

Demonstrate two independent consumers, stale worker cannot effect, unknown version retained, crash/reclaim, duplicate/reorder, rollback inbox+effect, payload access denied to unassigned consumer. Use actual scoped test tooling; no command is frozen by wave text.

## Evidence to leave

PostgreSQL schema/role migration receipts, concurrency/fault traces, old/new INV-119 test transition and outputs.

## Independent review

Strong protocol/PostgreSQL independent review of leases, fencing, transaction boundaries, retention, role-bound functions.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
