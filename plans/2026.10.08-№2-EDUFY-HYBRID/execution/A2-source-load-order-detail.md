# A2 source load order — bounded detail

2026-10-09. Author `cheap_literal_callbacks`. **Detail only; implementation held
for separate independent review and root exact-path grant.** Initial cwd/Git root
Edufy, clean HEAD38fc28204f35deb57f3149916111edb298e954f3. Current source pins
1957 at6864725e6cf34b25ab2dbcbe306394a5db575653; all15 source owners/A2 pending.
Previous callback implementation is already committed/reviewed and is preserved.
No current immutable candidate source counts have been measured for this detail.

## Actual missing mechanism and narrow result

Revision 2 addresses independent finding SL-D1. Current public/index.php directly requires bootstrap/runtime.php using
`__DIR__.'/../bootstrap/runtime.php'`, then calls edufy_runtime_preflight at file
scope. Bootstrap/app.php has the analogous prior `__DIR__.'/runtime.php'`
require. The declaring file contains unconditional compile functions; current
other-file lookup availability remains pending despite this exact prior load.
Only public/index.php is an initial eligible primary PHP entrypoint under the
new private fresh-target-CLI premise below. bootstrap/app.php is invoked after
unknown upstream execution and stays pending. Artisan is a genuine primary
entrypoint, but the current *.php inventory does not parse that extensionless
file; this revision does not silently add it or claim its callsite accepted.
Existing include-site spelling containing public/../ is not canonical gate
authority. This is a concrete source-backed first availability case, not a finite
target allowlist. No product bootstrap is executed to collect declarations.

Current generated Composer metadata was read from independently checked School
fixture (75 locked technical packages,28 eager files), with autoload_files.php
and autoload_static.php ordered identifiers/paths equal. Metadata/hash/source
witnesses are artifacts/A2/source-load-order/observed-metadata.json. This is a
fixture metadata observation, not new immutable candidate counts. Existing
composer-projection.php inspect preserves array order but discards identifiers;
artifacts.py currently compares locked autoload.files membership as sets.

Composer's actual getLoader caches its loader before eager loading. Its per-file
global identifier guard is set before require, and a prior/preseeded identifier
can skip a listed file. Reentrant getLoader may return while later files are
unloaded. Therefore this batch records exact ordered Composer metadata but
**does not turn membership/order or loader return into loaded declarations**.
Conditional `!function_exists`, version/extension-gated and nested helpers remain
pending without a separately audited successful-load/guard/control-flow protocol.
No guessed namespace shadow disappearance or global fallback follows file order.

## API, fields and identity

Public scan/source_symbols APIs retain root/php/scratch arguments: no caller
load-list, accepted flags, alternate executable or inspection JSON authority.
Coverage remains exact `{scanner,php_files,sites,classifications}`; existing site
path/span/kind/enclosing identities remain. Preserve original include raw targets,
including public/../ spelling; canonical paths come from a private AST relation.
Function resolved targets may change only with the new exact source witness;
record every such delta separately from unchanged physical site identities.

Authoritative sidecar adds exactly `load_order:{composer,includes,availability,premise}`.
`premise` is privately derived startup/entrypoint authority described below;
unknown/missing premises cannot establish any new availability.
Existing functions/constants/runtime_producers/lookups/callbacks shapes remain;
lookups add status `prior_literal_include_function`, with their witness in the
separate availability map. No source coverage schema enum change: existing
resolution:source handles this one new verifier-derived function status.

Composer descriptor exact fields:

```
{status,metadata,files,guard}
metadata:{path:sha256}
files:[{id,index,path,sha256}]
guard:{mechanism,global,availability}
```

Statuses are absent/ordered_metadata_only/metadata_pending. Metadata binds
vendor/autoload.php, autoload_files.php, autoload_static.php and autoload_real.php
when present. Ordered identifiers/index/relative paths/hashes derive offline from
their exact ASTs and agree across array/static representations; validate existing
locked package file membership without trusting a supplied order. Parse actual
generated loader/static-class relationship and guard form; unsupported mutation
stays metadata_pending. Guard records composer_global_guard_before_require,
__composer_autoload_files and runtime_pending. **No loaded=true field.** Full
Composer ordering regeneration and actual startup/guard-state proof are later
dependencies; this descriptor grants no source availability or producer closure.

Include descriptor keyed by existing include site ID:

```
{path,sha256,byte_span,operator,raw_target,anchor,target,context,
 statement_span,sequence_span,statement_index}
target:null|{path,sha256}
```

Operators retain include/include_once/require/require_once distinctions. Initial
eligible anchor is exact __DIR__ with literal concatenations, no variables,
wrappers, include_path/CWD-dependent bare strings or inferred dirname calls.
Normalize its literal dot segments against the calling file's directory, then
require canonical target inside the same staged root, in full parsed PHP
inventory, with no symlink component and exact hash. Escapes/missing/unsupported
paths have target:null/context:runtime_pending. Exact anchored paths can carry
context:top_level_sequence only for a direct statement-list expression load.
No owner may supply target/context/statement index or accepted declaration.

Availability witness keyed by function lookup site ID:

```
{kind,include_site_id,declaration,caller_context,premise_sha256,prefix}
kind:prior_literal_include_function
declaration:{name,path,sha256,byte_span,availability:file_compile_function}
caller_context:{statement_span,sequence_span,statement_index,scope:file}
```

Only the first eligible direct load in a proven primary entrypoint can support
the later reference in this revision. Same-file/namespace statement-list order
is required in addition to the startup/entrypoint/prefix protocol below; source
AST dominance and disk SHA by themselves are explicitly insufficient. Reference is file execution, outside function/method/
closure/default/attribute contexts. Any goto in caller keeps new availability
pending. No branch/loop/try/catch/callback/transitive load inference; no include
inside an assignment/return/conditional expression as the dominating load in
this first rule. Require include statement end before the later reference's
containing statement, with exact sequence identity/ordered AST indices.

Target declaration must be the one unique declaration for the selected FQN,
unconditional file_compile_function, with exact complete inventory path/hash/span.
Other differently named functions in that file are allowed. In this first new
availability rule the target top-level AST is declarations/imports/declare/empty
only, with no executable expression/include/return/throw/class/trait loading.
Function bodies are not invoked or assumed pure. runtime.php meets this bounded
declaration-only condition. An early-return fixture remains valid PHP semantics
but is not an eligible target in this narrowed first rule. A loaded file may
return before an unconditional compile declaration and still supply it; it does
not supply a skipped conditional/nested declaration. Includes inherit variable
scope, but declared function FQNs remain parser-authoritative. Native authority,
imported names, namespace fallback blocking and ASCII case rules stay intact.
Classes/constants/aliases gain no function availability rule. Existing same-file
function and prior-const/goto restrictions are unchanged.

## SL-D1 correction: startup, primary identity and entire prefix

Independent target counterexample is preserved in review-owned
source-load-detail-review/wrapper-challenge-result.json. Replacing the `file`
wrapper makes a direct anchored require execute virtual bytes while disk hashes
remain unchanged; the intended compile function is absent. Historical own four target
observations are startup-target-semantics.json; amended cases are
startup-target-semantics-v2.json: ordinary fresh startup, exact
native define/microtime prefix, file-wrapper replacement, and configured prepend.
The replacement preserves the wrapper-name set. The prepend changes included
files/config while leaving user-function/class lists empty. Neither a wrapper
name nor fresh internal-symbol inventory is sufficient loader authority.

**Proposed new trusted code path, held for exact grant:**
`scripts/hybrid/source-load-state.php`, a small PHP collector executed as the
primary script directly by existing `artifacts.target_php([fixed_collector],
own_temp)`. It has no arguments, include/require, product autoload, reset/restore,
user named functions/classes or custom executable selection. It emits startup
observations, never accepted flags. Existing internal-symbols.php and fixed
entrypoint-runner.php remain byte-identical. This new file and protocol require
independent re-review/root grant before any production edit.

Python source-coverage `_analysis` privately invokes the fixed collector on every
new analysis/verification when php='target'. Exact response fields:

```
{schema_version,php_version,sapi,ini,included_files,user_functions,
 user_classes,autoloaders,wrappers,extensions,composer_files_guard}
ini:{auto_prepend_file,auto_append_file,opcache.preload,opcache.enable_cli,
     opcache.file_cache,zend.multibyte,zend.script_encoding,disable_functions}
```

composer_files_guard is exact `{present:boolean,type:null|string}` and must
be absent/null; any preseed (even an empty array) stays pending. All fields/types
are validated. Require target8.5.8/CLI, no prepend/append/preload/
file cache/script encoding/disabled functions, CLI OPcache disabled, multibyte
compilation off, sole included path exactly the trusted collector, no user
functions/noninternal classes/autoloaders. The extension/wrapper sets are pinned
by actual reviewed target snapshot plus immutable image identity; drift stays
pending and cannot be repaired by resetting a wrapper in the collector. Names
are supporting startup observations, never a native-wrapper identity test.
The premise is the **audited default startup of this immutable PHP image with
no upstream user execution**, supported by the exact invocation/collector bytes
and snapshot. The snapshot alone does not prove an arbitrary existing process.
No `-n`, injected -d override or disabling a real startup hook is proposed: such
changes would measure another process and mask the state being checked.

Source `load_order.premise` exact fields:

```
{status,toolchain,collector,observations,entrypoints}
status: fresh_target_cli_primary | runtime_pending
toolchain:{php_version,image_digest,helper_sha256,compose_sha256}
collector:{path,sha256}
entrypoints:{path:{status,sha256,source_manifest_sha256,revision,prefix}}
prefix:{sequence_span,statement_spans,sha256,allowed_operations}
```

Raw observations and prefix are derived only by trusted code. Coverage scanner
identity incorporates new collector, target helper/Compose bytes and canonical
observations digest; changing collector/helper/ini/native inventory invalidates
old proof bytes. A canonical typed fingerprint covers exact PHP/SAPI/ini, sorted
extension/wrapper names, user symbol/autoloader emptiness and reserved guard state;
the trusted collector path is validated separately because task locations vary.
Expected fingerprint/initial-symbol constraints are stored only as reviewed
common implementation constants after grant, derived from this own target
evidence. Owner runtime metadata cannot select an expected fingerprint or symbol
set. Experimental reviewed initial type fingerprint is
`02727437b0bfd57af6a3830befdeb300ff8c773b8973ef0a0ab1897f6f4e87ef`;
its raw observation schema is retained in the v2 receipt. A production collector
schema difference requires explicit reviewed recomputation, not copying this
digest across different fields. Native-symbol digest remains independently recomputed with unchanged existing
collector and included in identity. No supplied startup JSON, loaded flag, load list, accepted
annotation or arbitrary `file_loader_native=true` grants authority. Python
verification repeats collection independently; a direct scanner request can
never substitute for that private verifier authority. Existing source_symbol API
retains arguments; a non-target/local PHP scan returns runtime_pending premise.

Primary identity derives from existing artifact reader's exact primary paths
(artifacts.py::refresh declares artisan/public/index.php as guarded runtime
entrypoints), verified immutable source manifest and staged artifact toolchain.
The private source-coverage context reader uses existing read-only
`artifacts.committed/document` APIs: validate an immutable artifact revision,
fetch its profiles/artifacts/source entries and exact primary Git blobs, and
compare staged paths/hashes and full source manifest against that revision.
A root's self-authored artifact.json revision/entrypoint flags are merely inputs
to this comparison, never authorization. Missing artifact/projection provenance,
wrong source kind/owner, changed Git bytes, absent process role or generic PHP
root yields runtime_pending. No root manifest or artifacts.py mutation is needed.
For the initial parsed primary public/index.php, require owning immutable
profile to contain http and exact bootstrapped index file. Artisan remains
unparsed_pending; no extensionless inventory expansion is requested here.

Audit **every AST node executed before the first include**. Initially allowed:
comments/empty statements, namespace/import and strict_types declare, plus the
one exact global `define('LARAVEL_START', microtime(true))` expression with
unpacked/named/variable calls absent and both calls confirmed fresh native.
Global namespace/no function alias/source shadow is mandatory for those calls.
Reject any additional top-level assignment/call/class declaration/attribute/
constructor/eval/exit/branch/try/loop/goto/include, user error/autoload/signal
handler registration or other expression. Compile declarations elsewhere in the
primary are conservatively rejected too. Audit the entire preceding AST, not a
regex search for unregister/register: harmless-looking user calls can mutate
loader state. Lookup's containing statement is immediately after the first
include, and its evaluation before the selected call may contain only literal/
__DIR__ operands and exact native dirname. No preceding unknown operations or
additional loads between include and lookup. Target declaration-only AST is
also checked as above. Prefix hashes/spans and lookup ancestry are replayed;
function-body/conditional/nested/goto lookups remain pending.

The existing public/index prefix qualifies syntactically; it is not executed
as product evidence. bootstrap/app has imports but is an upstream-loaded file
whose loader could already be altered; it stays pending. Arbitrary files with
identical anchored require syntax stay pending. HTTP/FPM preload/prepend/server
state and invocation through a wrapper/previous bootstrap are not covered by
this fresh-target-CLI source premise. This descriptor does not accept HTTP
runtime boot, C2 behavior, successful bootstrap completion or whole source gate.
If independent review finds the CLI premise insufficient for this source gate,
keep all new availability pending and ship ordered Composer metadata alone;
never force two positive preflight sites.

Original path components are inspected before normalization: a symlink or
missing directory in `component/../target` cannot disappear into a safe witness.
All components and normalized target stay inside RO staged root; no source bytes
are executed by scanner or collector. Runtime include may fail/unreach later
site; availability describes only this proven compile declaration after a
successful first native load, not guaranteed application success.

## Gate and callback compatibility

Every supported include edge must use the independently derived canonical target
path/hash relation. A bare/CWD/include_path/variable path cannot close by matching
a supplied relative edge. Retain raw site spelling and compare edge canonical
target, never globally relax safe_relative or allow source-root escape. Existing
runtime include producer records remain; no synthetic accepted producer flag.
Exact file/site/classification/edge inventory checks are unchanged.

Source classification on a new function lookup requires matching availability
witness, verified private premise/prefix hashes, actual earlier include site
with include resolution and boot/active stage, exact target/declaration bytes
and actual ordered AST context. Neither
include nor its source dependent can hide behind inert/nonloading/alias/classmap
admission. A supplied annotation or proof cannot manufacture the witness. Direct
and staged verifiers derive this privately, retaining fresh native authority.

The same rule may support ordinary function calls, exact literal dynamic function
strings and the already reviewed literal callback sites only with an equivalent
file-scope prior-load witness. If callback lookup gains this status, dispatcher/
callback/companion active classifications, producer provenance and exact edges
remain mandatory; only this source-availability whitelist extends. Variable/
method/named/unpacked/forwarded producer forms remain pending. Function bodies
merely located after a load do not gain availability: they can execute earlier.

## Research and real semantic challenges

Real Perplexity initial query returned no answer (structure failure); simpler
second query succeeded. Both outcomes/raw synthesis and primary URLs are
research.json. Independently opened official Composer schema Files section,
version2.10.2 AutoloadGenerator source, PHP function/include/require manuals.
No Swiss Knife Man skill/workflow/command/protocol or foreign project was used.

Actual standalone11 PHP8.5.8 probes, exit0 each, are target-semantics.json with
literal PHP/Compose argv/output/source hashes. Unconditional function after
included return exists; conditional after return/false does not; reached guard
does. Exact prior require and require_once supply the compile function. Goto
skipped include and body call before include throw Error before target body.
Preseeded Composer guard skips a listed file. Reentrant loader returns with later
target absent, then outer completion defines it. Bare relative include fails in
the actual helper CWD. Fixture body counters are bounded evidence, not universal
effect or product startup proof. No product autoload/bootstrap/DB executed.

Required implementation cases: actual public/index→bootstrap/runtime AST witness
with private startup/immutable primary premise; bootstrap/app and artisan pending;
standalone semantics of all four include operators; eligible first-load/FQN lookup; explicit eligible callback
after first include; unconditional after return stays semantic-only/pending target; conditional/nested/duplicate
declaration; body-before-load, later include, goto, branch/try/catch load;
unsupported bare/CWD/include_path/variable/URI path; canonical inside-root dot
segments versus escape/symlink/missing/hash drift. Corrupt/reorder/omit/duplicate
Composer identifier/static entry/metadata bytes and cache/reentrancy assumptions
must never yield loaded availability. Forged load list/accepted field/status,
source declaration/hash/span/context, omitted include/function site or edge,
inert/alias/classmap admission, native/collector/parser/helper drift reject.
Add wrapper replacement (including same wrapper-name set), harmless unknown call,
unknown upstream include, fake primary path/revision/source owner, preseed/prepend
startup, enabled CLI cache/preload, missing collector/changed helper and forged
startup/prefix/hash/span negatives. No foreign executable or fixture accepted
flag may manufacture a premise. Preserve actual UTF8 file capture and all13 callback/12 symbol/13 coverage/9 staged
regressions; add a new scoped source-load-order suite. No broad test run/DB.

## Planned exact scope and command gate

After separate review/root grant only: common source-scan.php, source-symbols.php,
source-coverage.py; new tiny source-load-state.php described below (requires its
own exact-path grant); optionally one narrow offline helper/new test-source-load-order.py
and exact relevant fixtures/tests. No Composer projection/helper/runtime/kernel/
bootstrap/root-manifest/schema/status/owner code edit is requested. If a shared
schema/API change becomes necessary, re-detail rather than silently widen it.

Target remains existing pinned PHP8.5.8/image
sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad,
RO project/rootfs/network none/no DB/ports/bounded own writable output; fixed
runner/internal-symbol collector bytes unchanged. The proposed new collector is
a distinct explicitly reviewed protocol and enters scanner identity. New execution scratch only under
storage/hybrid/source-coverage/source-load-order; evidence under this batch's
artifacts/A2/source-load-order. At detail time only that artifact directory and
this detail are written, apart from existing helper's unavoidable invocation
receipts. Root integrates/commits; author does neither.

After root verifies eligible immutable revision/lock/1957 source pins, planned
candidate command is artifacts.py candidate --revision
38fc28204f35deb57f3149916111edb298e954f3 --runtime learning --package-inputs
storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json
--output storage/hybrid/source-coverage/source-load-order/candidate-learning
--php target. Materialize only after grant, compare immutable pre/post exact
PHP/physical sites and witnessed target/status deltas; record new current counts
and remaining producers/conditional lookups, never reuse cf9 historical counts.
Independent implementation review follows. Full staged gate and all owners stay
pending; Composer conditional-helper readiness/general load completion is not
declared solved by this first direct include witness.

Primary references: [Composer Files](https://getcomposer.org/doc/04-schema.md#files),
[Composer2.10.2 generator](https://raw.githubusercontent.com/composer/composer/2.10.2/src/Composer/Autoload/AutoloadGenerator.php),
[PHP function declarations](https://www.php.net/manual/en/functions.user-defined.php),
[include](https://www.php.net/manual/en/function.include.php),
[require](https://www.php.net/manual/en/function.require.php).


Revision2 primary research: startup-research.json preserves actual Perplexity
answer and independently opened PHP manual sources. New target command was
Python import of existing artifacts.target_php. Historical four argv remain in
startup-target-semantics.json; amended seven literal argv/replayed observations
and own experimental exact-shape premise comparisons are in
startup-target-semantics-v2.json. Native-prefix defines the fixture function;
replacement returns virtual-loader/function absent with equal disk hashes and
wrapper-name sets. The post-replacement user-class state fails the initial
fingerprint. Configured harmless prepend, reserved Composer guard preseed, file
wrapper prepend preserving actual probe bytes, and enabled CLI cache all fail
the startup premise. This challenges loader-state authority rather than relying
on a reset or an owner accepted flag. These experimental comparisons are not
production gate code. All seven actual v2 cases exited0; the four unsafe startup
variants and post-wrapper state rejected the experimental premise. Historical
v1 probe bytes are archived as startup-state-v1.php with the original hash.
Native-prefix fixture emitted an undefined `$effects` global warning when its
function counter ran; the returned function result/startup observations remain
recorded, and this experiment is not a zero-effects or warning-free test claim.
These are semantics/observations only; no proposed production collector or
source availability implementation was written, no candidate materialized.
References: [file wrapper](https://www.php.net/manual/en/wrappers.file.php),
[wrapper replacement](https://www.php.net/manual/en/function.stream-wrapper-unregister.php),
[prepend/append](https://www.php.net/manual/en/ini.core.php),
[included files](https://www.php.net/manual/en/function.get-included-files.php),
[CLI options](https://www.php.net/manual/en/features.commandline.options.php),
[OPcache startup](https://www.php.net/manual/en/opcache.configuration.php).
