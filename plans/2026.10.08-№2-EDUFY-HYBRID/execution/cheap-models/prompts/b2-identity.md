# B2 — Identity, principal, rights, and K1

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Implement login/session/API boundary, scalar Principal DTO, service authentication/audience exchange/online validation, and K1 canonical-reference guard. Separate principal from school membership. Build AzGuard/Chatom adapters only against actual package APIs; User ORM never spreads across profiles.

## Owned paths

`Modules/Identity/**`; exact owning K1 migrations/function; `packages/contracts/**` for wire DTOs only if assigned; scoped auth tests. Do not edit consumers’ business authorization rules.

## Required readings

`waves/B-services.md` B2; `contracts.md` R1, R3, K1, O2; identity provider A2 receipt; actual installed auth package APIs.

## Known contracts and boundaries

Typed scope school/ministry/club/person/platform with owner/id/purpose; null school_id grants no system privilege; school owns school grants/consent; online revoke/merge/expiry/unavailable explicit; K1 checks/locks authoritative account row in caller transaction without exposing personal columns or user writes; caller role validated; same lock order as merge.

## Dependencies

A2/A3/A5; B1 for event integration. C1/C2/etc adapters depend on these versioned contracts.

## Acceptance

Auth audience/CSRF/session and forged actor/service denials; membership separation; concurrent merge/reference race; K1 search_path/temp object/role membership/escalation tests. Run only isolated scope; exact command from existing tooling, not invented.

## Evidence to leave

Auth/K1 migration and runtime-role traces, denial/race receipts, protocol/schema versions and exact command output.

## Independent review

Strong independent auth + SQL review required; challenge role identity, merge lock ordering, online revocation, audience and replay boundaries.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
