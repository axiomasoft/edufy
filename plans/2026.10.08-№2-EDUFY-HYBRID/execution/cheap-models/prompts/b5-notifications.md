# B5 — independent Notifications

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Make Notifications independently composed: owner-provided recipient intent/audience/visibility, Identity resolves contact, Notifications owns preferences and external intents. Remove ResolveRecipients provider requirements on Journal/Clubs/School. Recheck sensitive owner authorization before send; crisis routing works without optional AI.

## Owned paths

`Modules/Notifications/**`; bounded contract changes owned here; scoped notifications tests. Producer owners’ intent implementations remain in their slices.

## Required readings

`waves/B-services.md` B5; `contracts.md` E1, W1 recipient row, R3, O1; accepted A2/A5 contracts.

## Known contracts and boundaries

Minimal payload and explicit owner authorization reference; no foreign recipient ORM/provider; durable state distinguishes accepted/unknown external outcome from no send; dedupe/replay and merged recipient handling; crisis mandatory recipients retained when AI/commerce absent.

## Dependencies

B1/B2/B4 and current producer contracts from A5.

## Acceptance

Independent composition; duplicate/replay; visibility revoke; merged recipient; timeout after provider accepted; external channel sandbox; no owner means explicit unavailable. Use actual scoped tests/commands discovered.

## Evidence to leave

Trace of package/provider loading, recipient/version contract evidence, durable delivery/reconciliation state, test outputs.

## Independent review

Independent review of privacy, stale visibility/auth race, uncertain external send and crisis route.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
