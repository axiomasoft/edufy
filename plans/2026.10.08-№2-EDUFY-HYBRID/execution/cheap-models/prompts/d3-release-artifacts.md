# D3 — artifacts and independent releases

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Extend immutable builds with runtime composition/schema range/contracts/catalog/private package provenance and isolated digests/caches/storage. Prove compatible N/N+1 provider/consumer operation, pending-event replay, worker drain/restart, separate migrator, and bounded profile secrets.

## Owned paths

Existing build/deploy artifact manifests and Docker/build files; owner release metadata; scoped release test harness. Do not publish/deploy.

## Required readings

`waves/D-verification.md` D3; `contracts.md` O2, O1, E1/K1/K2; A2 artifact/source receipts and B protocol schemas.

## Known contracts and boundaries

Each service chooses image digest independently. Actual image layer/source inspection is required here; A2 materialized-tree/source-free ancestry is not D3 proof. Compatible schema/API and K1/K2 signatures cover declared window; rollback does not destructive-down; old pending payload decoders remain; incompatible deploy rejected before switch.

## Dependencies

A3/B protocols, D1; behavior-ready profiles and package blockers explicitly shown.

## Acceptance

Use actual build pipeline and record exact command; verify image digest/layers, cold/cached boots, mixed versions, pending replay after rollback, broad/fake-role denial. No release publishing. If no check exists, mark blocked.

## Evidence to leave

Immutable build receipts, layer/source scan, N/N+1 matrix, drain/replay evidence, secret/migrator denial and exact outputs.

## Independent review

Strong independent supply-chain/release protocol review; N/N+1/event/K1/K2 compatibility required.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
