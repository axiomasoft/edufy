# C6 — Public and Admin

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Give Showcase explicit publish/withdraw facts and own projections/cache; build separately composed Admin BFF HTTP/auth/UI with owner commands only. No foreign providers/models/tables; minimal UI reflects implemented capabilities. Critical operations validate at owner; bounded freshness is explicit.

## Owned paths

`Modules/Showcase/**`, Admin composition paths identified under A2, related BFF routes/views/config and owned API contracts; no other module paths.

## Required readings

`waves/C-domains.md` C6; `contracts.md` W1 Admin→owners and domain→Showcase rows, R1/R3, O1; A2 profile receipts.

## Known contracts and boundaries

Public/admin boot independently. BFF never reads/writes domain table directly and does not load all providers. Owner audit remains source of command truth. Reorder/withdraw/expiry handling cannot restore stale publication; freshness claim is bounded and stated.

## Dependencies

A5/B1/B2/B4; C1–C5 owner APIs for any enabled integration.

## Acceptance

Test publish/withdraw reorder and expiry, direct SQL denial, unavailable owner, no foreign routes/providers; test Admin command audit at owner. Use discovered scoped checks.

## Evidence to leave

Composition trace, owner command audit, stale projection ordering/rebuild and role-denial evidence.

## Independent review

Independent auth/publication review of authorization at owner, stale withdrawal and BFF boundary.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
