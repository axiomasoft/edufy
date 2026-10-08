# A5 — versioned contracts, impact graph, CI tasks

**Suggested routing:** gpt-6.1-sol high. For SQL/auth/security/protocol-heavy work, retain a stronger independent reviewer even when implementation uses a cheaper model.

## Goal

Make existing A1 links actionable: versioned wire schemas/errors/idempotency, producer state, consumer expectation, task envelope, contract impact graph, and bounded agent task files. Doubles must encode reject/unavailable/timeout/stale. Previous contract artifacts must remain independent from current-checkout DTOs. A changed/unknown dependency must fail closed.

## Owned paths

- `architecture/manifests/contracts.json`, `architecture/manifests/capabilities.json` and related task/impact metadata; `.github/**`; existing contract fixtures/CI selectors; `scripts/hybrid/**` only for the narrow verifier/selector. Inspect current files before naming additions.

## Required readings

`waves/A-foundation.md` A5; `contracts.md` R1, E1, W1, O2; `testing-and-agents.md`; A1 links/ledger reports.

## Known contracts and boundaries

A1’s links are evidence, not complete runtime graph; no foreign import; wire payload excludes Eloquent/closures/PHP class names/serialized foreign jobs; doubles are explicit states; CI unknown-edge and incompatible-contract fail closed; 15 profile structure statuses remain separate from behavior.

## Dependencies

A1 accepted; A4 supplies safe task runner. Required before D1; producer/consumer slices B/C maintain their contracts.

## Acceptance

- Contract break and introduced foreign import fail the scoped check; an unknown edge expands/fails impact selection, never silently skips.
- Contract artifacts are versioned and use stable independent schemas/fixtures.
- All 15 profiles get structure result; unfinished capability remains visible.
- Command source: use the actual CI selector and validator discovered in repo; wave defines behaviors but no canonical command spelling. Report literal commands/results, or mark missing checker as blocked.

## Evidence to leave

Contract examples, impact graph records, intentional mismatch/foreign import/unknown-edge negative evidence, CI output.

## Independent review

Independent review of versioning/backward compatibility and unknown-edge selection; include an API/contract reviewer.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
