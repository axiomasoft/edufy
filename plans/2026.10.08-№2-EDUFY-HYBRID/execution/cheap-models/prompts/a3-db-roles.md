# A3 — database schemas, roles, and resources

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Implement owner-scoped PostgreSQL schemas/roles/resources from the accepted A2 manifest; remove unnecessary cross-service FK/cascades while keeping valid service-local constraints. Split migrator and runtime privileges, default privileges, sequences/functions, and per-profile cache/session/queue/storage namespaces. Provide K1/K2 implementation hooks only under their specified owners and least privilege. Never touch dev data or destructive dirty migrations.

## Owned paths

- Owning migrations and database configuration only after inventorying exact paths; `architecture/manifests/**` only for required manifest additions; scoped database tests/evidence. Do not edit unrelated modules or broad root app composition.

## Required readings

`waves/A-foundation.md` A3; `execution/A-detail.md` A3; `contracts.md` R2, T1, K1, K2, O1; `boundaries.md`; accepted A2 manifest/artifact evidence.

## Known contracts and boundaries

R2 owner schemas; runtime cannot read/write/DDL foreign schemas; service-local FK are real; migrator/runtime split; K1 Identity-owned narrow canonical-reference guard; K2 Files-owned atomic prepared binding; fixed search_path/schema-qualified objects/revoke PUBLIC EXECUTE in same DDL transaction; no blanket users/files grants.

## Dependencies

A1 catalog/data accepted; A2 manifest accepted. B2 owns K1 behavior and B3 owns K2 behavior; A3 creates no broad workaround.

## Acceptance

- Fresh install/rebuild on disposable PostgreSQL 16 is reproducible.
- Each owner migration set does not discover foreign domain migrations; owned CRUD passes and foreign data/DDL is denied under runtime role.
- Audit schema/table/sequence/function privileges, default privileges, PUBLIC execute, role memberships, cascades/FKs, package migration discovery.
- Preserve all material identities/data on the current workspace; no dev DSN is a test target.
- Command source: read accepted runner/tooling and DB test definitions, then return literal scoped commands; this plan does not name a canonical CLI command. If none exists, report acceptance blocked pending a safe check rather than inventing one.

## Evidence to leave

Disposable DB migration/grants receipts, effective privilege matrix, SQL object/FK attribution, commands/output, role/search_path negatives.

## Independent review

Strong independent PostgreSQL/security review required, especially SECURITY DEFINER/K1/K2, role inheritance, fixed search_path, function grants, concurrent write invariants.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
