# D4 — clean install, recovery, and handoff

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

On a disposable environment prove clean install of profiles, reference bootstrap, shared DB restore, delivery pause/resume, and reconciliation for credit/files/lifecycle/audit. Remove only temporary mechanisms with proven replacements; update passports/quickstart/ADR/contracts/status and outstanding obligations.

## Owned paths

Disposable environment scripts/evidence; docs/status explicitly assigned for this task. No local/dev/prod data reset and no product publication.

## Required readings

`waves/D-verification.md` D4; `contracts.md` O1/O2/E1/W1; all accepted A–D evidence; `foundation-reconciliation.md`; `status.json` and handoff.

## Known contracts and boundaries

21 modules/15 profiles/all ledger edges/33 FOUNDATION obligations accounted; structure/behavior/release separate; Library/Tutoring not products; SocKit blocker remains for dependent community gate. Never report full-program completion while required blocker or slice open.

## Dependencies

D1–D3 and required existing-product behavior gates accepted.

## Acceptance

Run only disposable install/restore/recovery procedures already established; provide exact command/toolchain and complete logs. No canonical command given by wave; discover pipeline syntax. If recovery environment is unavailable, record precise blocker.

## Evidence to leave

Install/restore/reconciliation logs, versions, final obligation matrix, current status/handoff and unresolved blockers.

## Independent review

Independent final evidence audit; check every phase status against actual receipts and all historical obligations.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
