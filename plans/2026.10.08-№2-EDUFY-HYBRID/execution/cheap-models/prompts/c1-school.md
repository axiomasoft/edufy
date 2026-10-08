# C1 — School domain

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Complete school behavior across SchoolOrg, Contingent, Timetable, Journal, Analytics. Preserve local educational transactions/contracts; replace cross-service adapters for Identity, Files, Moderation, AI, Billing, Clubs, Tutoring, Showcase. Analytics consumes minimal facts. School publishes suppressed/versioned Government aggregates and reference/interval/audience ports.

## Owned paths

`Modules/SchoolOrg/**`, `Modules/Contingent/**`, `Modules/Timetable/**`, `Modules/Journal/**`, `Modules/Analytics/**`; assigned `packages/contracts/**` only for producer schemas; profile-specific evidence.

## Required readings

`waves/C-domains.md` C1; `contracts.md` G1, W1, E1, R1/R3; A1 ledger rows for these owners; B1–B4/B5 contracts.

## Known contracts and boundaries

Existing enrollment/transfer, journal/parent visibility, timetable, consent, archive scenarios work without foreign providers. AI/commerce cannot write school state. Government receives aggregates with suppression before transfer and version/completeness. All five modules’ ledger edges have owner/API outcomes.

## Dependencies

A5; B1–B4 for integration and B5 for notifications; A4 runner.

## Acceptance

Run isolated original cases plus rollback/tenant/parent access, actual aggregate provider verification and external failure cases using existing tests. No command is specified by wave: report exact discovered command or missing-check blocker.

## Evidence to leave

Per-module and service traces, ledger closure, school transaction test output, aggregate contracts and negative foreign-provider evidence.

## Independent review

Independent review of academic scope, privacy, owner boundaries and transaction semantics.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
