# A2 source symbols — bounded implementation checkpoint

2026-10-08. Detail independently reviewed in
`A2-source-symbol-detail-review.md`; goto correction incorporated. Initial
pwd/Git root were Edufy, clean HEAD
`cb4b28073e19a0feefbdbd2b18059e021adf270e`. No commit/push, DB, product boot,
owner/runtime/kernel/Composer/Docker/status/root-manifest edits by this author.
Other agents' changes preserved. **Source closure remains RED/pending.**

## Result and exact scope

Offline two-pass AST inventory now records functions, namespace/global const and
literal runtime define declarations with exact path/hash/span and availability.
It never loads product/package autoload to collect code. Lists preserve duplicate
declarations. Ordered PHP lookup honors function/constant imports, group imports,
namespace/global fallback, qualified/FQN/namespace-relative names and function
versus constant case rules. Dynamic strings ignore lexical imports; classes never
get function fallback. Conditional/nested/other-file declarations stay pending.
Same-file compile functions can be proven, including forward namespace shadowing.
Prior same-file namespace const is limited to top-level execution and files with
no goto; any goto blocks availability without a must-execute proof.

Exact coverage/site shapes remain unchanged. New authoritative `source_symbols`
API provides a separately recomputed sidecar. Scanner identity binds scanner,
helper, parser, native collector bytes and actual native inventory. Shared and
direct gates reject caller-native drift for functions/constants/classes/aliases;
native function/constant classifications must agree with actual lookup. New
`resolution:source` accepts only proven same-file availability. Class aliases
cannot resolve functions/constants. Eval, dynamic define and runtime callback
producers independently reject until audited; eval previously lacked a name site.
Inert proof, callback/source hashes, classmap and exact file/site/edge gates remain.

Changed implementation/test paths: `scripts/hybrid/source-scan.php`,
`source-symbols.php`, `source-coverage.py`, `source-coverage.schema.json`,
`test-source-symbols.py`, `test-source-coverage.py`, `test-staged-source-gate.py`,
and `tests/Architecture/Runtime/SourceCoverage/syntax.php`. Existing scanner
fixture's pretend native app was replaced by an offline same-file source app
declaration; real native collector now supplies its gate inventory. Test scripts
accept bounded scratch/evidence destinations. Fixed entrypoint runner and internal
collector bytes unchanged. Root authorized the narrow source classification enum
and existing permitted runner scratch subtree.

## Real projections, without acceptance

Actual `artifacts.py candidate --revision cb4b28073e19a0feefbdbd2b18059e021adf270e
--runtime learning --package-inputs storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json
--output storage/hybrid/source-symbol-resolver/candidate-learning --php target`
returned exit0, 73 packages /6077 files, schema0 quarantine. Receipt SHA
`19ec83c302513ddac3d0d5c5e9388c9d43ca1551bdab446cdcc24c4eacf43fda`.
The explicit existing package receipt matches this immutable revision lock.

Fresh actual owner scan retains **5466 PHP /141767 physical sites /0 parse errors**,
including 5380 vendor and10 generated Composer PHP. PHP bytes and every physical
path/span/kind/enclosing site were compared with the pre-change scan: identical.
Null targets fall **28597 →8779**, with19818 newly resolved sites and0 newly null:
function_call19869→1047 (18822 resolved), constant916→10 (906 resolved),
declaration_constant90→0. No declaration_function_call closure is claimed.
411 functions =26 compile-file +385 runtime declarations;120 runtime define
constants. Lookups:53326 native,37 same-file source functions,1799 exact-name
availability pending,28 namespace availability pending and188 missing. There are
**1963 pending/missing function lookups and52 constant lookups**: some already
have exact syntactic target, so null-target count is not semantic closure.

Historical full framework projection independently rebuilt/re-scanned:
**5408 PHP /140646 sites /28400→8722 null targets**, function_call19724→1039,
constant913→10, declaration_constant90→0; same5380 vendor/10 generated/0 parse
errors. This is a distinct fixture, not the real learning artifact. Old receipts
were not overwritten. The intended19724 group is reduced by18685;1039 remain
conservatively unresolved, not fake-resolved by shipped declarations.

Real candidate source sidecar records eval3, runtime_callback176 and
include_load801 producers. Full actual gate reran using actual Composer inspection
and selected candidate composition; it rejected `Unaudited runtime symbol/callback
producer`. Schema0 receipt unchanged; no promotion/accepted owner result exists.
Remaining candidate null groups: dynamic_class397, dynamic_function1218,
dynamic_method240, resolver_argument1655, include61, static_access2053, type1073,
class_constant335, new366 and other smaller groups in candidate-counts.json.
Exact source helper availability (env, app, enum_value, config, etc.), disabled
extension functions such as gmp_strval, loaded-file/conditional provenance and
unsupported callback semantics remain pending.

## Literal checks and evidence

Commands/exit/output hashes: `artifacts/A2/source-symbol-resolver/commands.json`.
All target calls used existing PHP8.5.8 image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
network none/read-only/bounded writable/no DB. Host PHP8.4.1 checks are separate.

- `python3 scripts/hybrid/test-source-symbols.py -v`:12 PASS; same `--php target`:
  12 PASS. Actual PHP probes and negatives cover imports/groups/casing/shadowing,
  qualified/relative/class fallback, runtime/nested/unloaded declarations,
  const ordering/body/goto, define/eval/callback producers, function/constant/
  class/alias forged native inventories, native/collector/source drift, omitted
  classification, schema unsupported resolution/fields and forged source closure.
- `python3 scripts/hybrid/test-source-coverage.py --scratch-root
  storage/hybrid/source-symbol-resolver/regressions`:13 PASS; same `--php target`:
  13 PASS after the preserved environmental failure below.
- `python3 scripts/hybrid/test-staged-source-gate.py --framework --php target
  --scratch-root storage/hybrid/source-coverage/source-symbol-resolver/regressions
  --evidence-root plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-symbol-resolver`:
  9 PASS,0 skips; includes actual route/console and typed artifact pipeline.
  Host without --framework:4 PASS,1 explicitly skipped framework class.
- Four Python in-memory syntax checks, three host PHP lints and scoped Git diff
  whitespace check:PASS. Actual target semantic probe PHP_VERSION is8.5.8;
  goto witness throws undefined constant, with forged source gate rejection.
- `python3 scripts/hybrid/test-composition.py`:exit5,0 tests, concurrent owner
  setup dependency `Foreign executable class: Platform\Contracts\LifecycleSchoolDirectory`.
  Reported to root; no out-of-scope fix or typed-suite acceptance claim.
  After School/root narrowed that fragment, the exact command was independently
  repeated:36 PASS,exit0; both the initial RED and final log remain in commands.

Initial target source run failed writing helper-owned
`storage/hybrid/a2-tooling/invocation-*/output.log`/`cleanup.log` with errno28;
failure log retained. Inodes were53%, later free space1.7GB. Cause beyond the
receipt write is unproven. Own duplicate baseline command output was losslessly
compressed; standalone retry passed. Initial staged run exposed required fixed
runner scratch prefix and unbound empty-fixture scanner identity; tests now use
the root-authorized existing permitted subtree and actual collected identity.
Both initial failure logs remain evidence. Fixed runner was not widened.

Procedural disclosure: during disk diagnosis a global `docker ps --format ...`
incidentally listed unrelated container names, including Insiders. No unrelated
source/files/logs/service inspection or mutation occurred; no further such
metadata commands were run. No Swiss Knife Man skills/workflows were read.
Independent implementation reviewer must use fresh project-only evidence.

Complete current scan and source sidecar have deterministic gzip archives with
compressed/decoded SHA ledger in candidate-counts.json; native-inventory.json and
native-receipt.json retain fresh target symbols/toolchain. source-hashes.json pins
every changed tool/test and unchanged fixed helpers. Key hashes: scanner
`f3d70cc896430e7630ab2df4e3a366a7900dd742c697515c1b7a5fcbfe3fec53`,
source helper `52c842830d83ff1b7b8adfec46d122276154cd372c12d814096db7d45cb9db79`,
site inventory `3dd9714bbcf8b65cb44c2fec982cc1df9eeb7f7b1ea97d1ff0b3023075290d18`,
source symbols `d33bac0dd2a284afb7950664872f707143c24af37e95504d7d999df191bacaca`.

## Handoff and independent implementation review

Independent implementation review completed:
`A2-source-symbol-implementation-review.md` accepts this bounded checkpoint,
with5 new target cases and independently checked candidate archive/physical
site/file hashes. Root separately checked10 tool/test/helper hashes and both
compressed/decoded archive ledgers. These reviews do not accept real source
closure. Further reviewer challenges remain fresh native
authority, namespace shadow/conditional availability, goto dominance exclusion,
function/constant/class and alias separation, duplicate/source/hash/span identity,
schema negatives, unsupported producer rejection and unchanged complete real
projection. No author self-acceptance. Remaining operation:
`cheap-models/prompts/00b-audited-dynamic-mechanisms.md` first proposes one audited
literal callback mechanism; Composer loaded-file and Container/FSM/job callbacks
are named dependencies for subsequent independent details. All source owners/A2
and15 final trees/112 boots remain pending.
