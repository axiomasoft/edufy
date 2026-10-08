# D2 — integrations, faults, and DB budget

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Exercise real cross-owner chains and failure/concurrency modes under actual roles; measure workload on the same A1 dataset and publish connection/performance budgets. No empty-database scale claim and no exactly-once claim beyond evidence.

## Owned paths

Scenario-specific integration harness/config and evidence paths; no product source edits unless the failed owner task is explicitly returned.

## Required readings

`waves/D-verification.md` D2; `contracts.md` E1, W1, K1/K2, O1; A1 dataset/load budget evidence; relevant B/C acceptance records.

## Known contracts and boundaries

Chains include school→Government; vetting→Files/Moderation; AI↔commerce→Content; community→Moderation→Notifications; academy→School; public/admin→owners; lifecycle carriers. Inject kill/reclaim/reconnect/duplicate/reorder/missing owner/delayed reply/version mismatch/scan revoke/merge/credit races. K1/K2/transport use actual roles.

## Dependencies

Relevant B/C feature slices accepted; A1 dataset and budget baseline fixed.

## Acceptance

Record reproducible configs/results for critical invariants, uncertain effects/recovery, p95/throughput/CPU/I/O/connections/lock waits/backlog. Use existing load/fault runner, do not invent claimed commands or mutate dev data.

## Evidence to leave

Fault/concurrency/load records, workload/toolchain hashes, before/after budget report and known limitations.

## Independent review

Strong independent protocol/SQL/performance review; especially no-loss boundaries, actual roles and representative workload.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
