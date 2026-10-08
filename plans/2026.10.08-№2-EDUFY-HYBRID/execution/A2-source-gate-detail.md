# A2 source gate — narrow integration detail

2026-10-08. Implementation pending independent detail review. Existing 11-test
 AST scanner/verifier floor is retained. All owner source statuses remain pending.

Role boundary: the independent detail reviewer now authors this implementation
at root's request after unavailable new agent slots. Its prior review is retained
in `A2-cheap-batch-detail-review.md`; another agent must independently review the
revised detail and implementation. No self-acceptance is permitted.

## Acyclic candidate, subject and promotion projections

1. `artifacts.py candidate --revision <source-revision> ...` materializes the
   exact owner/kernel/contracts and locked packages from pending canon. It does
   not need accepted coverage. Candidate `artifact.json` has schema_version=0
   and state=quarantined; existing production preflight accepts only version 1,
   so candidate cannot enter a production boot. Integrity-only candidate check
   returns pending, never source verified. Test runner uses explicit in-memory
   test RuntimeSelection and real runtime/framework classes, never preflight
   bypass in production or a fake handler.
2. Build projection is the exact selected owner composition, source_files,
   package inputs, contracts and selected declared source edges **without**
   proof/coverage pointers or source acceptance flags. Original source revision
   is pinned. Generated Composer suffix uses this build projection, not proof,
   acceptance bundle or artifact SHA. Build provenance hashes are calculated
   from projections of input manifests with those acceptance-only fields
   removed recursively, never from a manifest containing this artifact SHA.
3. Subject projection is `{php_files:path→sha256, authoritative_classmap,
   packages, selected_process:{process,records}}` before attaching proof.
   Neither artifact receipt, acceptance bundle, proof bytes/pointers nor JSON
   evidence enters this subject. All PHP, including generated and vendor bytes,
   stays included. Records containing unsupported proof metadata are rejected.
4. `artifacts.py promote --artifact <candidate-root> --coverage <pinned-JSON>
   --proof-inputs <edge-ID-to-pinned-pointer-JSON>` attaches only inert JSON evidence,
   verifies hashes and shared staged gate, then changes receipt version/state
   to 1/accepted and rehashes complete evidence/inventory. It does not rebuild
   or mutate PHP. Failed verification leaves version 0 and never publishes an
   accepted receipt. Proof inputs identify independently pinned evidence bytes,
   rather than requiring the future final receipt hash or a future Git revision.
5. Accepted bundle is generated **after** promotion and lives outside the
   artifact. Compiler calls ordinary artifact verify and compares exact owner
   records, source_files and source edges (proof path relocation normalized,
   proof byte hashes retained) with current canon. Bundle SHA/path/status fields
   are excluded from build provenance only; source/record/capability/package
   changes are never excluded. Repeated promotion with unchanged evidence has
   the same subject; changed canon cannot reuse old artifact acceptance.
   Exact omission whitelist: top-level composition `source_edges_status`,
   `source_edges_coverage`; per-profile artifacts spec `source_edges_status`,
   `source_edges_coverage`; and `proof` only on entries inside `source_edges`.
   No generic recursive key stripping: record/capability IDs named like these
   fields and all record/callback/source hashes remain real build input.
6. Ordinary `prepare`/`verify` remain accepted-only. Prepare reads reviewed
   coverage/proof bytes from pinned inputs and uses the same materialization
   then gate path; it cannot silently fall back to candidate success. Tests
   challenge candidate-as-production, stale current canon, recursive bundle
   SHA identity, promotion failure and subject drift.

## Explicit pending bindings and method admissions

- Extend pending executable kind with `binding`, requiring existing exact
  `{abstract,concrete,lifetime,provider}` fields, a named unavailable capability,
  selected process/provider provenance and owner source hashes. Provider and
  config loading remain active or rejected; they cannot be hidden as pending.
  Align compiler record validation and inert admission ID kinds with schema.
- This shape permits owner declarations, not container-proof acceptance. Until
  a reviewed real container mechanism covers make/alias/nested/build/direct-new
  and callbacks, shared source verifier rejects inert binding proofs. Identity
  and Files therefore keep source closure pending even after owner probes.
- Owner constructor/method admission precedes effects for direct construction
  paths that bypass beforeResolving; original service dependencies are resolved
  only after admission. Any reachable bypass keeps its edge pending/rejected.
  Common lane changes no owner classes; root coordinates these owner edits.
- Source-backed typed package descriptors also distinguish named Gate ability
  `{target,class,method,provider}` from model policy, and handler class/method
  from actual `{callbacks:{listener:{path,line,sha256}}}` closure provenance.
  Symbolic event requires exact offline AST Event::listen literal witness in
  its registering source. Listener/ability target must be concrete with actual
  public callable method, including verified inherited/trait alias lookup.

## Interfaces and staged identity

- Keep `scan(root, php='target')` and the exact file/site/classification shape.
  Recompute every shipped PHP file, including vendor and zero-reference files;
  require exact equality. Do not exempt generated Composer files or packages.
- Add shared `verify_staged_gate(root, coverage, edges, composition, runtime,
  inspection, packages, php='target')`. Inputs classmap come from the builder's
  target `invoke_projection('inspect', ...)`, internal symbols from a fixed
  target collector, not user-supplied coverage JSON. Validate records/provider
  and callback source hashes against the same staged inventory, including
  pending registrations used by admission.
- Accepted compiler coverage pointer refers to a versioned bundle:
  `{schema_version:1, profiles:{runtime:{artifact:{path,sha256},
  coverage:{path,sha256}}}}`. `artifact.path` identifies the immutable staged
  `artifact.json`; its parent is the staged root. `coverage.path` identifies
  the immutable owner coverage JSON. Exact profile set corresponds to accepted
  statuses. Compiler calls artifact verification and compares staged owner
  records, sources and classified edges with compiler canon. This avoids
  supplying a forged classmap or accepting a non-null pointer.
- Artifact `runtime/source.json` carries `source_edges_coverage:{path,sha256}`.
  `prepare()` copies reviewed coverage bytes and inert proof bytes from the
  pinned source revision into `runtime/`; final receipt independently hashes
  these bytes. `verify()` always invokes shared staged verification after
  existing package/autoload checks. Empty/incomplete accepted inputs fail.
  Historical pending manifests remain readable and fail closed at acceptance.

## Invocation proof and scope

- Preserve noncyclic subject fingerprint over exact PHP source bytes,
  authoritative classmap, package receipt and selected process composition
  `{process,records}` before proof data is added. No proof/final-artifact hash
  is used inside this fingerprint.
- Fixed trusted runner under `tests/Architecture/Runtime/SourceCoverage/`;
  proof JSON cannot select arbitrary executable code. Runner bytes and pinned
  PHP 8.5.8 image digest are verified. Verifier reruns actual entrypoint cases
  on the staged subject and compares observed outcomes to stored proof.
- Derive exact cases from selected pending composition records, supported
  registration semantics and scanner seam evidence. Cases cannot be declared
  solely by proof JSON. Require real provider registration for route/command;
  dispatch through RuntimeRouter and RuntimeConsoleApplication. Direct
  `requireCapability()` calls and fake throw-first handlers are rejected.
- Observe named `App\\Runtime\\CapabilityUnavailable`, exact envelope,
  physical foreign-source/class absence and zero foreign autoload attempts.
  Observe constructor/callback/serialize/unserialize/failed/DB/network/dispatch
  counters with explicit limits on what is instrumented. Do not fabricate
  completeness of effect observations.
- Initial supported real mechanisms are route/console unavailable admission.
  Job/event/container/FSM and existing alias/nested/failure/retry/sync paths
  require separately reviewed concrete executable semantics; unsupported cases
  remain rejected and cannot accept inert bodies. Route/console fixtures prove
  framework mechanisms, not business readiness or closure of all owners.
- Add only AST-provable resolution (lexical self/parent and direct literal
  dynamic targets) with negative tests; late static/runtime variable targets
  remain pending. No namespace/FQN allowlist or guessed finite target sets.

## Validation and review gate

Preserve existing 11 host and target checks; add missing coverage/file/site/
edge/proof/case negatives, accepted-but-incomplete compiler/artifact negatives,
stale source/callback/provider, envelope/effect/autoload and parser uncertainty
mutations. Execute actual framework harness with pinned offline target helper,
without DB/network/product fakes. Preserve literal command/output receipts and
hashes in `artifacts/A2/source-gate/`. Report unresolved dynamic/source gates;
do not promote accepted status until independent security/protocol review.

Reviewer challenges: compiler/staged root identity, authority of inspection,
proof-subject cycles, independently derived case completeness, actual framework
entrypoint execution and honest scope of effect counters. No commit/push.
