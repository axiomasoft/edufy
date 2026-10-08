# C2 — Government domain

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Move jurisdiction authority to Government and remove J1 cross-owner school denorm writer. Keep correct immutable history/access semantics; consume School suppressed aggregates with generation/completeness. Reuse Gov read models/exporters. Use Identity DTO, Files K2, Moderation API/request revision. Make rebuild/annual reports real durable jobs and HTTP boundary.

## Owned paths

`Modules/Government/**`; Government schema/migrations and owned contract artifacts; no School module code except a separately authorized producer contract file.

## Required readings

`waves/C-domains.md` C2; `contracts.md` G1, E1, K2, R3, W1, O1; INV-83 transition and Government A2 receipt.

## Known contracts and boundaries

Authority changes locally with history/audit/outbox; stale school projection cannot retain old authority. No School PII/ORM join. Reports have durable state; late/incomplete prescreen cannot authorize current revision; Files binding uses K2.

## Dependencies

A5/B1–B4; C1 true producer aggregation; C5 moderation provider contract as applicable.

## Acceptance

Verify history/revision, transfer/export race, delayed projection, late/incomplete moderation, K2 rollback, suppression/backfill/generation switch, role denials. Preserve INV-83 old/new test rationale. Use real scoped tooling only.

## Evidence to leave

INV-83 old/new test receipts, role denial traces, aggregate generation and report job evidence.

## Independent review

Strong auth/data-boundary and SQL review for jurisdiction races, export access, K2 and projection revisions.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
