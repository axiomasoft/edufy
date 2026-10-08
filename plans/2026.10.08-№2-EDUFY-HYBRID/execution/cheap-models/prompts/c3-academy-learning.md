# C3 — Clubs and Tutoring

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Finish standalone Clubs scenarios; preserve Tutoring as an honest structural skeleton with explicit capability discovery/not-implemented outcomes. Move school overlap, parent confirmation, vetting/files onto owner contracts. Academy has no synthetic school; optional community dependency never controls club existence. Do not add a new Tutoring product.

## Owned paths

`Modules/Clubs/**`, `Modules/Tutoring/**`; owned contract fragments for these consumers; no edits to school/community provider behavior.

## Required readings

`waves/C-domains.md` C3; `contracts.md` W1 club/schedule rows, R1/R3/K2; A2 profile receipts; relevant A1 link ledger.

## Known contracts and boundaries

Club local/school cases work with typed interval outcomes off/warn/block/unavailable; NULL school means overlap not applicable; unavailable never clears a required block. Repeated materialization/parent scope explicit. Tutoring’s missing product use cases remain not implemented and no fake success.

## Dependencies

A5/B1–B4; C1 for school interval/participant port; C5 only optional community.

## Acceptance

Test school/external club, overlap mode outcomes, repeated materialization, parent scope, moderator unavailable; prove Tutoring skeleton capability discovery. Follow existing test syntax only.

## Evidence to leave

Club scenario output and contract fixtures; Tutoring structure/capability receipt; owner-edge closure.

## Independent review

Independent review for scope mixing, NULL semantics, external club authorization and skeleton honesty.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
