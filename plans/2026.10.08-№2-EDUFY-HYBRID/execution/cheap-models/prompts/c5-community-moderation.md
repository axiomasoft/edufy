# C5 — Community and Moderation

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Complete community/social and Moderation boundaries. Enforce mandatory pre-screen before exposure; decisions bind request/content/policy revision. Preserve report/cascade/crisis if optional AI or commerce is unavailable. Use actual SocKit/Chatom packages and profile-limited discovery.

## Owned paths

`Modules/Social/**`, `Modules/Messenger/**`, `Modules/Moderation/**`; package provenance/contracts assigned to these owners only.

## Required readings

`waves/C-domains.md` C5; `contracts.md` W1, E1, R1/R3/O1; A2 source-closure receipts; old FOUNDATION P5.5/SocKit blocker artifacts.

## Known contracts and boundaries

Production SocKit remains a hard community behavior/release blocker until real package+adapter evidence exists. FakeSocialDriver is test-only and never closes it. No content exposure before required verdict; changed revision invalidates verdict; stale verdict cannot publish; crisis works without optional AI/commerce.

## Dependencies

A5/B1–B5; C4 AI optional for crisis; C1/C3 consumers use versioned contracts.

## Acceptance

Run actual package integration, exposure denial before verdict, revision invalidation, tenant/membership checks, crisis without AI/commerce, delete replay. If SocKit absent, record blocker without fake proof. Existing tooling only.

## Evidence to leave

Package version/provenance and integration traces, moderation decision revision receipts, exposure denial and crisis outputs; preserve SocKit blocker link.

## Independent review

Strong auth/moderation/package security review; verify no fabricated SocKit evidence and no exposure window.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
