# C4c — Content and Library owner slice

**Suggested routing:** gpt-6.1-sol high for code; gpt-6-luna high only for mechanical work after contracts are fixed.

## Goal

Implement Content immutable revisions and QA/legal/age/moderation/entitlement/Files gates. Preserve Library as a structural skeleton without invented product behavior.

## Owned paths

`Modules/ContentStudio/**`, `Modules/Library/**` and owner-specific contract/test/evidence files only. Do not edit Moderation, Files, AI, Commerce, or other owner paths.

## Required readings

`waves/C-domains.md` C4; `contracts.md` W1, E1, O1/O2, R1/K2; owner A2 receipts and A1 link ledger.

## Known contracts and boundaries

Only Content owner publication makes content visible. Verdict binds exact content/policy/request revision; changed content invalidates it. Entitlement and file checks use owner protocols. No fake video/TTS in production; Library remains not implemented wherever no feature exists.

## Dependencies

A5/B1–B4 integration contracts and A2 content profile accepted. Publication requires the actual Moderation behavior/contract from C5; owner implementation can use explicit component doubles before C5 integration.

## Acceptance

Prove pending/incomplete/rejected moderation denies publication, revision change invalidates prior verdict, expired entitlement/Files failure denies, and Library reports capability absence. Do not treat a component double as publication integration.

## Evidence to leave

Immutable revision and publication gate traces, denial outcomes, Library structure/capability receipt, exact command/toolchain results.

## Independent review

Independent content/moderation/auth reviewer checks revision binding, no exposure window, entitlement/file checks, and skeleton honesty.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
