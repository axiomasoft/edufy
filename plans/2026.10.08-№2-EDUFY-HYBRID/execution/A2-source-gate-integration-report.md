# A2 source gate — bounded integration checkpoint

2026-10-08. **Implemented bounded mechanisms; full source closure RED/pending.**
Root explicitly limited this execution to the next stable checkpoint. No owner
accepted status, whole-A2 acceptance, business readiness, DB run or commit/push.
The prior independent detail reviewer became this author at root's request;
its old review remains history and does not independently accept this change.

## Changed paths and stable APIs

- `scripts/hybrid/source-scan.php`: preserve exact coverage shape/all PHP bytes;
  resolve lexical self/parent and literal dynamic class/function targets;
  preserve binary-string sites as unresolved; distinguish exact AST Event::listen
  literal identifier from executable class references. Offline declarations
  mode provides concrete class/method/parent/trait/alias metadata without product
  autoload. Late static/trait consumers/runtime variables stay unresolved.
- `source-coverage.py`: shared `verify_staged_gate(root, coverage, edges,
  composition, runtime, inspection, packages, php='target')`; fresh target
  internal-symbol collector; full exact file/site/classification/edge equality;
  staged provider/callback hashes; supported route/console case derivation
  independent of proof JSON, including every HTTP method and alternate-record
  omission rejection. Fixed trusted runner reruns actual observations and
  compares stored proof. Unsupported container/event/job/FSM/alternate semantics
  reject inert acceptance. External accepted bundle is verified against actual
  staged artifact and current source/record/capability/package canon.
- `artifacts.py`: `candidate`, `verify-candidate`, `promote`, accepted `prepare`
  and `verify` share integrity/source checks. Schema 0 quarantines unverified
  trees; normal verify and existing production preflight reject it. Both prepare
  and promote publish schema 1 only after actual gate success. Promotion adds
  JSON only, keeps PHP unchanged, and failed promotion leaves schema 0.
  Build provenance/suffix omit exactly contextual source status/coverage pointers
  and source-edge proof fields, preserving real sources/records/capabilities.
- `composition.py` / `composition.schema.json`: pending binding exact
  abstract/concrete/lifetime/provider/capability; no pending provider/config
  disguise. Actual closure handler callback variant, named Gate ability, exact
  symbolic event AST witness and concrete/public callable method validation.
  Independent review's invented-event/interface/missing-method failures now have
  regression negatives. `test-composition.py` baseline derives current canonical
  counts and retains exact mutation deltas, foreign and determinism negatives.
- New exact schemas: `source-coverage.schema.json`, `source-bundle.schema.json`,
  `source-proof.schema.json`; fixed helpers/real unsafe original fixtures under
  `tests/Architecture/Runtime/SourceCoverage/`; `test-staged-source-gate.py`.
  No owner, runtime, kernel, Composer/Docker, status or root artifact manifest edits.

Accepted bundle producer: `source-coverage.py bundle --root . --artifact
<verified-root> [--artifact <other-root>] --coverage <external-bundle.json>`.
Promotion proof-input JSON maps every inert edge ID to `{path,sha256}`;
coverage/proof bytes are pinned independently of the future final receipt.

## Actual checks and evidence

Literal argv/output/exit receipts: `artifacts/A2/source-gate/commands-final.json`.
Source/helper/schema hashes: `source-hashes.json`. Actual target observations,
subject/runner/toolchain pins and observation limits: `framework-mechanisms.json`.

- `python3 scripts/hybrid/test-source-coverage.py`: **13 PASS** on host PHP 8.4.1.
- Same command `--php target`: **13 PASS**, pinned PHP 8.5.8/image digest
  `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
- `python3 scripts/hybrid/test-composition.py`: **36 PASS**. Includes independently
  requested symbolic foreign event, interface listener, absent handler/ability
  method and real inherited/trait alias/visibility/abstract negatives.
- `python3 scripts/hybrid/test-staged-source-gate.py --framework`: **8 PASS**.
  Real owning fixture provider invokes original route/command registrations;
  RuntimeRouter dispatches GET and HEAD; RuntimeConsoleApplication runs the
  actual command. Named unavailable precedes original target construction,
  foreign source/class load and instrumented effects. This is framework mechanism
  evidence, not product owner readiness. Original fixtures contain unsafe body
  and lifecycle sentinels; handlers are not fake throw-first implementations.
- Staged mechanics: **5,408 PHP / 140,646 sites / 0 parse errors**;
  **5,380 vendor PHP and 10 generated Composer PHP included**, no exclusions.
  **28,400 unresolved sites** remain; complete classifications were not invented.
  Missing generated inventory, accepted-empty artifact, missing alternate
  admission, wrong envelope/effect/case and unsupported mechanisms reject.
  Failed promotion keeps schema 0 and exact original PHP hashes.
- Host Python/PHP syntax checks and scoped `git diff --check`: PASS.
  Standalone non-framework command now has 4 PASS on host and target and skips
  framework explicitly; it includes the real artifact typed-pipeline regression below.

Observation limits are recorded honestly: target constructor/callback/serialization/
failure sentinels, container DB/HTTP/bus traps and network-none/read-only target
helper. There is no universal PHP opcode/effect interceptor and no accepted proof
for arbitrary container/callback/event/job/FSM mechanisms.

## Independent implementation repair

Reviewer `cheap_source_impl_review` reproduced a Major after the shared staged
gate: the legacy artifact edge loop still required every target to be a class,
rejecting a closed `true` constant, and required each source to be an owner
source_files entry, rejecting checked vendor/generated sources.

Narrow fix: post-gate source membership/hash uses the complete checked staged
inventory; the class-only target check is removed because the strong typed gate
already proves class/function/constant/include resolution and exact edge coverage.
Owner/module/export/package/generated-file restrictions, load-stage validation,
inert admission IDs and immutable proof checks remain.

New regression invokes **actual artifacts.verify, actual Composer inspection,
scanner and internal collector**, with no gate/inspection stub: closed owner
`true`/literal `strlen`, locked vendor `false` and generated `null` sites pass.
Changed PHP bytes and an extra unclassified edge still reject. Literal host and
target outputs are appended to commands-final.json under the independent-review
repair phase; final source hashes were regenerated. The original 8 framework
mechanism checks remain separately recorded. Independent reviewer
`cheap_source_impl_review` rechecked the original true/vendor repro and reran the
new pipeline on host and pinned target: PASS, Major resolved, bounded checkpoint
accepted. This repair does not promote a real owner source status.

## Actual owner materialization dependency

Current immutable HEAD `55c650f9110cbc75d474bbb4c342647145142b10` cannot materialize
learning with its committed source manifest: `Committed source digest mismatch:
app/Runtime/CacheIdentity.php`. Existing retained package receipt initially failed
`Package receipt belongs to another lock`. A new in-project snapshot of the exact
HEAD package lock succeeded: 82 packages, input SHA
`f4bcf7384d85d4feef1b015ab5c2b88c68ad54e309fae046e42977e79ba53faf` under
`storage/hybrid/source-coverage/packages/`. The controlled framework tree uses
actual locked package bytes and Composer target projection, never neighboring
projects. Root must refresh exact source provenance after stable owner/common
review and retain its new immutable revision. No stale pin/status was bypassed.

## Concrete next cheap resolver/guard batch

1. Add authoritative offline source declarations for functions/constants and
   exact PHP namespaced fallback semantics. Largest unresolved group is
   **19,724 function_call**, plus 913 constant and 90 declaration_constant sites.
   Derive candidates from AST declarations and target internals; reject runtime
   conditional/ambiguous definitions. Never relabel these as pure markers.
2. Audit precise Composer loader/include and Laravel Container resolution
   mechanisms against closed classmap and actual selected provider factories:
   **391 dynamic_class, 1,197 dynamic_function, 1,649 resolver_argument and 60
   include** sites. Literal/lexical dataflow can close bounded exact cases.
   Generic factory/callable paths require separately reviewed executable admission
   semantics, including interface→concrete raiseEvents=false, make/build/direct-new,
   nested/alias/failure paths and real callback provenance. No guessed namespace
   or finite-target allowlist; unsupported sites stay RED.
3. Address **2,042 static_access / 1,069 type** unresolved sites, especially trait
   consumers and late static binding, from exact inheritance/trait metadata.
   Resolve only AST-proven final targets or reviewed finite consumer relations.
4. After root's fresh immutable checkpoint, candidate-materialize learning/admin,
   capture complete per-site classifications for all shipped package/generated
   bytes, then exercise full gate/promotion and independently review. Until then
   these fixtures cannot stand in for even one accepted real owner profile.

Independent implementation review must challenge staged-vs-canon identity,
promotion/prepare publication, callback/record source authority, trusted runner
and derived case completeness, effect limits, typed callable/event negatives and
the remaining conservative source gates. This author cannot supply that acceptance.
