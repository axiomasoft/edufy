# A4 — isolated module/service test runner

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Extend existing safe test runner with module unit/application and service component compositions. Module mode loads only that module and closed kernel; service mode loads its profile. PostgreSQL cases involving connected local data use the real owning-service schema/FKs. Keep reference fixtures separate from these proofs. Reattribute tests by behavior and retain FOUNDATION case links. Library/Tutoring remain skeletons.

## Owned paths

- Existing test tooling/fixtures and configuration discovered by inspection; `architecture/**` only for test ownership/trace manifests; runner-owned tests. Confirm every exact path before editing; do not edit domain business code except owner fixture registrations in explicit modules.

## Required readings

`waves/A-foundation.md` A4; `contracts.md` T1, R1/R2/O1; `testing-and-agents.md`; accepted A2 manifest.

## Known contracts and boundaries

V3: zero discovery is not PASS; Journal and Government run without foreign providers/migrations/resources; module SQL proof has necessary local FK and schema; doubles cannot mask missing production capability; production config rejects fake.

## Dependencies

A2 accepted; A3 schemas/roles available before PostgreSQL runner acceptance.

## Acceptance

- 21 module invocations exist, with explicit skeleton state where applicable; same module can run concurrently under distinct TEST_RUN_ID/resources.
- Journal/Government isolated runs show no foreign providers/migrations/resource collisions; dev DSN and another run’s ID are rejected before DDL.
- Discovery count and actual trace are nonzero when expected; zero discovery is reported blocked/fail.
- Commands: discover existing runner interface first and use its actual syntax. No canonical command is defined in the wave; do not invent a claimed command.

## Evidence to leave

Runner/config revisions, command receipts, resource preflight rejects, two-module and same-module concurrent records, SQL/FK traces.

## Independent review

Independent reviewer should inspect preflight order and production-fake denial, plus concurrency/resource isolation.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
