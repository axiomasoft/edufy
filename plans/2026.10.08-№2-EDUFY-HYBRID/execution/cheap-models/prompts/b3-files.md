# B3 — Files and atomic binding

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Implement Files upload/scan/download API, immutable versions, separate storage/worker, owner authorization protocol, prepare and K2; replace AttachableRegistry foreign ORM callbacks. Keep network/scanning outside caller transaction.

## Owned paths

`Modules/Files/**`; Files-owned K2 migration/function; wire contract files explicitly owned; scoped binding/upload/scan tests. Do not edit domain approval rules except narrow consumer seam if assigned.

## Required readings

`waves/B-services.md` B3; `contracts.md` K2, E1, R1/O1; actual Files storage/scan package APIs; A3 grants.

## Known contracts and boundaries

K2 is a Files-owned narrow capability; prepared op binds caller/object/version/actor/expiry and one use; locks current clean verdict/binding in fixed order, rejects rebind/stale/revoke, participates in the same PG transaction as strict approval; no network/scan inside transaction; later revoke blocks future download; owner authorization remains with domain.

## Dependencies

A2/A3/A5 and B2; B1 for events.

## Acceptance

Prove approve/bind rollback together; scan revoke vs approval serialization; stale/expired/foreign prepare denied; retry/deadlock; denied download after revoke; actual role/search_path/temp-object/forged op checks. Use existing isolated DB tests; do not invent a command spelling.

## Evidence to leave

SQL race/fault traces, K2 function/grants source review evidence, API outcomes and test receipts.

## Independent review

Strong independent PostgreSQL/security review required: SECURITY DEFINER, session_user identity, pooler/SET ROLE, row locks/non-key verdict, replay/deadlock.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
