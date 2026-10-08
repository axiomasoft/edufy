# A2.0 — complete source coverage and inert-admission gate

**Suggested routing:** gpt-6.1-sol high for implementation; stronger independent security/protocol review for proof semantics.

## Goal

Replace the current “classified edges + proof hash” check with a complete, staged-source coverage and invocation-proof gate. Current `composition.py` accepts a non-null coverage pointer and per-profile `accepted` statuses, while `artifacts.py::verify()` checks only listed edges and immutable proof bytes. That permits incomplete ledgers. Preserve fail-closed pending status until the gate proves completeness and semantics.

## Owned paths

- `scripts/hybrid/source-coverage.py` and its exact schema (new implementation paths; establish schema filename after inspecting current structure).
- Narrow integration points in `scripts/hybrid/composition.py` and `scripts/hybrid/artifacts.py` required to enforce the gate.
- `architecture/composition/source-edges.json` and new coverage/proof schema or fixtures only as needed.
- `tests/Architecture/Runtime/SourceCoverage/**` (new isolated tests).

Do not edit owner modules/fragments, `app/Runtime/**`, `bootstrap/**`, root config/routes, `artisan`, `public/index.php`, kernel implementation, Composer/Docker, or status. Have the coordinator resolve shared-path integration if a minimal edit conflicts with active A2 owners.

## Known contracts and boundaries

The accepted source-closure contract is authoritative. Current `composition.py` accepts a coverage pointer/status but current artifact verification does not prove ledger completeness or semantic invocation. Do not set accepted flags to unblock artifacts; complete coverage and proof semantics first. Existing A1 lexical discovery is useful evidence, not a runtime call graph or complete staged source-site ledger.

## Required readings

`execution/A2-bootstrap-review.md` final section “Критерии интеграции source closure / inert admission”; `execution/A2-batches-draft.md` Freeze 1 source-edge section and §7; `execution/A2-artifact-report.md` open implementation gate; `execution/A2-execution.md`; `execution/A2-source-coverage-report.md`, `execution/A2-source-coverage-review.md`; current `scripts/hybrid/composition.py`, `artifacts.py`, `discover-links.py`, `token-scan.php`, and A2 manifests.

## Required evidence fields and semantics

- Pin collector/scanner version and source revision/hash. Inventory every shipped PHP file with path/hash, including files with zero references.
- For every syntactic reference site, emit a stable site ID, byte span, token role, resolved symbol/target, enclosing symbol, and source path/hash. Define an exact deterministic schema. Re-scan staged bytes and require equality of file and site sets against classification; no omitted file/site/edge, unresolved dynamic target, alias drift, or parser uncertainty can be accepted.
- Classify every source edge with existing Freeze 1 fields: stable `id`; owning `runtime`; `source:{path,sha256}`; exact `target`; `load_stage` (`declaration`, `boot`, `active_resolution`, `inert_body`); and for inert bodies `seam_id`, `operation_id`, `admission_record_ids`, `proof`. Unknown keys/targets do not become inert through namespace/FQN allowlists. Declaration/boot/active-resolution must close on owner/kernel/exact exported contracts/allowed packages.
- For inert proof, bind exact seam/operation/admission IDs, real registered entrypoint cases, runner hash/toolchain, expected outcomes, and a noncyclic subject fingerprint over source, classmap, package set, and selected process composition before adding the proof. Final artifact receipt hashes the proof separately; do not create a self-digest cycle.
- Execute the real route/command/event/job/container entrypoint. Capture the exact named `CapabilityUnavailable`, physical absence of foreign file/class, zero foreign autoload attempts, and zero constructor/callback/serialize/unserialize/failed/DB/network/dispatch effects. Include existing alias/nested/failure/retry/sync paths. Direct helper invocation or a fake that throws early is not proof.
- Verify proof schema, subject fingerprint, exact case coverage, outcomes, and proof source hash. Negative mutations for a missing file/site/edge/case/proof, stale source/callback/provider, wrong envelope, parser uncertainty, and any observed effect must fail.
- Empty coverage, a nonempty list, hashes alone, or `status=accepted` are never sufficient. Keep `source_edges_status=pending` unless all compiler and artifact checks pass.

## Dependencies

A2.0 schema/compiler and A2.1/A2.2 root paths exist in the current tree; inspect their current state. A2.0 composition schema/compiler exists but source closure remains pending. Owner registration lanes can proceed on nonoverlapping paths, but cannot claim source closure until this collector/verifier is accepted. This gate must pass before any profile source status is accepted, final artifact preparation, the 15 owner trees, or A2.5 matrix acceptance.

## Acceptance and available commands

Inspect and use existing interfaces: `python3 scripts/hybrid/composition.py` checks compiled documents; `python3 scripts/hybrid/artifacts.py check --revision <accepted-commit>` checks accepted source status and is expected to fail while the gate is pending. The source-coverage floor now exists: read `execution/A2-source-coverage-report.md` and `A2-source-coverage-review.md`, `source-scan.php`, `source-coverage.py` and `test-source-coverage.py`; `python3 scripts/hybrid/test-source-coverage.py` has 11 host fixture checks. Preserve this work and complete integration, dynamic resolution and actual harness. Report literal commands actually executed. Do not describe a proposed command as existing or passing. Run the documented existing catalog check only if your changes affect catalog inputs.

Acceptance requires missing-file/site/edge/proof negatives to fail; incomplete accepted ledgers to fail; complete staged inventory/site equality to pass; an actual inert invocation to prove zero foreign loads/effects; and compiler plus artifact verifier to consume the same classifications. Preserve output, source/toolchain hashes, and explicit pending owner profiles. No DB or business service is needed.

## Evidence to leave

Collector schema/version, scanner/source hashes, exact file/site inventory counts, compiler/artifact comparison, each negative-mutation result, real entrypoint receipt including zero effect counters and named outcome, noncyclic fingerprint inputs, command/output receipts, unresolved dynamic sites.

## Independent review

Reviewer must be independent from implementer and challenge parser completeness, staged-vs-worktree identity, autoload semantics, proof subject cycles, and whether the tested path is the actual framework entrypoint. Require security/protocol expertise.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
