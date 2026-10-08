# A2 source load availability v3 — SL-D2 and the missing launch authority

2026-10-09. Detail author `cheap_source_load_v3_detail`. **DETAIL ONLY; separate
independent review required. Availability is unfinished. Production grant: none.**
This replaces the process/premise proposal in v2, while retaining its ordered
Composer metadata, SL-D1 prefix restrictions and ordinary symbol/callback gates.
It does not turn diagnostic metadata into completion of the availability goal.

Entry HEAD `c4cc1287fe02024ce3e95f56ed3bd56dc42e7a39`; historical positive manifest
authority is 1960 unique paths bound to source
`31a6a6b697b69d084b15a1edc1d8a8f365f96985`. Seven common declaration moves in the
working tree belong to root and are independently reviewed elsewhere. They are
not a new immutable candidate or authority for this detail. All 15 source owners,
physical final trees and 112 cold/cached boots remain pending.

## 1. Actual API diagnosis and concrete dependency

`source-coverage.py::_analysis(root, php, scratch)` collects tooling-native symbols
and scans syntax once. `scan` and `source_symbols` have no product invocation.
`verify_staged_gate` passes its identical `source_inventory` into every role at
lines 234–249; `_SCANNED_SUBJECT` authenticates that reusable inventory only.
`verify_coverage` has runtime/role selectors but currently accepts source function
availability at lines 487–490 without a product-primary startup protocol.

`artifacts.target_php(command, writable_root, extra_env=None)` launches
`docker/compose.hybrid-tooling.yaml`: pinned image, entrypoint `php`, CWD `/app`,
RO checkout/rootfs, network none. Its arbitrary PHP argv are tooling, not a
registered product launch. `trusted_execute` launches the fixed
`tests/Architecture/Runtime/SourceCoverage/entrypoint-runner.php` as primary;
that script executes request setup and Composer before requiring runtime.php.
Its route/command invocation is an inert-admission mechanism, not native primary
startup. Its in-memory RuntimeSelection uses test identities. Keep that mechanism
and its bytes; do not promote it into launch authority.

The immutable profiles contain process role names. Composition process objects
contain providers, records, aliases and config, not executable, primary, SAPI,
PHP INI selection or actual launch. `artifacts.refresh_manifest` calling artisan
and public/index.php “guarded runtime entrypoint” establishes source ownership,
not an actual invocation. `artifacts.verify` proves tree/package/classmap integrity;
its `toolchain` is Composer build tooling, not a product runtime executable.
The application Dockerfile's runtime basis is a different image from tooling;
its environment enables OPcache and its upstream image has startup behavior.
Neither digest can silently substitute for the other's audited startup.

**Missing dependency LA-1:** a reviewed immutable product launch catalog and a
trusted launcher which authenticates actual native executable/startup/primary
against it. **Missing dependency LA-2:** audited initial native startup of that
actual runtime image, including the loaded native extensions. CollectorStartup
alone satisfies neither dependency. There is currently no covered product
primary, so all newly proposed cross-file source acceptances must remain pending.

The smallest initial extension supports one genuine fresh CLI console invocation
of the existing **artisan** primary. It does not claim FPM/HTTP, a worker's later
jobs, scheduler callbacks or upstream bootstrap/app availability. Extend the
scanner's file inventory by the exact immutable bootstrap entry `artisan`, not
by guessing all extensionless files. The actual unchanged scanner already parses
artisan successfully when explicitly given that path; the current default
`.endswith('.php')` inventory omits it.

## 2. Smallest immutable launch extension — requires a separate root lease

New `architecture/manifests/launches.json`, checked by new
`scripts/hybrid/launches.schema.json`, is an **external release authority**.
It is committed after source tree/image production, and is not embedded into the
same image with a self-referential final image digest. Its authority revision is
pinned by reviewed common launcher code; a candidate/owner cannot select another
authority revision. A release authority may reference a distinct source revision.
Changing that pin invalidates scanner identity and requires fresh verification.

Exact JSON keys, additional properties forbidden at every level:

```
{schema_version:1, startup_profiles:{id:Startup}, subjects:{source_revision:{runtime:Subject}}}
Startup = {image_digest,php_version,sapi,executable,executable_sha256,
           ini_selection,ini_files,extensions,wrappers,initial_state_sha256,audit}
ini_selection = {compiled_path,compiled_scan_dirs,loaded_file,scanned_files}
ini_files = {absolute_path:sha256}   // every actual selected INI byte, ordered list above
extensions = {name:{binary_path:null|string,binary_sha256:null|sha256}}
audit = {path,sha256}               // immutable, independently reviewed native startup audit
Subject = {source_manifest_sha256,root_lock_sha256,projected_lock_sha256,
           packages_sha256,classmap_sha256,autoload_sha256,profiles:{role:{variant:Launch}}}
Launch = {startup_profile,primary,argv,cwd,environment,filesystem,cache}
primary = {path,sha256}             // artifact-relative; exact committed bootstrap source
argv = [string,...]                // after executable; starts with exact primary path
environment = {name:string}        // complete resolved permitted process environment
filesystem = {owner_tree_sha256,read_only,source_free_base_digest}
cache = {mode,identity,files}
identity = {runtime,process,revision,composition_sha256,packages_sha256}
files = {artifact_relative_path:sha256}
mode = cold | cached
```

The first launch is `learning/console/cold`, primary `artisan`, native executable
from the audited product image, argv resolving to `[<owner root>/artisan,"list","--raw"]`.
The launch catalog must describe the actual product console contract used by
deployment and A2 boots, not just a special scanner fixture. No nonempty runtime
image/executable/config/hash can be filled from the known tooling digest.
These values are genuinely missing today; first collect and independently audit
the chosen runtime image and physical owner tree. An `audit` pointer or an owner
`accepted` flag is not approval: common code has a reviewed allowlist of the
complete startup-profile/audit digests, and verifies committed audit bytes.

The native startup audit must establish absence of PHP user execution before
main under that exact binary/module/config/environment composition. It covers
the binary and every built-in/dynamically loaded extension's startup behavior,
native file loader, PHP version/SAPI, INI selection/order and environment
interpolation. Require empty prepend/append/preload/file-cache/script-encoding/
disabled-functions, CLI OPcache disabled, zend.multibyte Off, no initial user
symbols/autoloaders/reserved Composer guard. Unknown custom extension, profiler,
tracer, startup hook or mutable cache cannot satisfy the first audit. Merely
observing module/wrapper names in another process is insufficient.

Pin or reject all startup-sensitive environment, including PHPRC,
PHP_INI_SCAN_DIR, LD_PRELOAD, LD_LIBRARY_PATH and image-entrypoint configuration
variables. Resolve and compare the complete environment privately; never log
credential values. The initial bounded proof launch has no credential inputs,
no DB or network. A production credential/environment reference extension needs
its own review before full product boot, including INI interpolation checks.
Do not run a shell entrypoint first and claim its resulting process was the
reviewed fresh native start. If deployment uses such hooks, audit the actual
hooks and startup or keep it pending. Do not use -n/-d/prepend/reset to make a
different startup look clean.

This launch extension changes deployment authority, not Laravel domain behavior.
R1/V1 require the actual owner tree and a source-free base; startup validation
cannot permit a full checkout/foreign image layer. V2 requires exact cold/cached
generation identities before cached PHP executes. The first cold console witness
is progress toward the actual A2 matrix, not one of the 112 accepted boots by
itself. Final acceptance still requires all 56 process pairs, both variants,
their real runtime images/entrypoints and separate product behavior evidence.

## 3. Private derivation and actual launch protocol

Proposed `artifacts.verified_build_subject(root, *, php='target')` factors the
existing candidate/inventory/package/Composer-inspection validation into a
read-only builder API which returns a private immutable subject plus classmap.
It must also replay source and input-manifest provenance against
`artifacts.committed/document` at the candidate source revision; a root's
self-authored artifact.json is not authority. It never calls source closure,
so `verify_staged_gate → build subject → source gate` cannot recurse.
Factoring this API must preserve every existing integrity check, quarantine
semantics and final promotion checks; it is a separately reviewed common edit.

New `scripts/hybrid/primary-launch.py` supplies:

```
_derive_launch(subject, runtime, role, variant) -> private immutable LaunchSpec
execute_primary(spec, owned_output) -> private ActualLaunch
validate_current_launch(actual, subject, runtime, role, variant) -> private authority
```

There is no public executable/argv/startup JSON/proof-executor parameter.
Runtime/role/variant are selectors only: resolve each through the pinned committed
catalog, exact independently validated subject and reviewed startup audit.
Match source revision/full positive manifest, sole primary blob, classmap,
locked packages/generated Composer files and exact process composition.
Compare real staged components, no symlinks, raw and normalized paths and hashes.
An absent catalog/variant/startup audit returns pending, never “best effort CLI”.

The launcher is the same product-native launch controller used for the declared
CLI deployment. It generates an exact owned container configuration from the
LaunchSpec, resolves image/executable/primary/argv/environment/mounts and executes
the primary **directly**. It validates the owned created container's immutable
image ID, native Path/Args, effective configuration, rootfs/mounts, no unknown
entrypoint/user code, and lifecycle exit. Inspect only that exact container, never
global Docker state. Verify executable/INI/extension bytes against the native
audit using image-native, non-PHP inspection before product execution; those
inspections are diagnostics and do not become the product primary. Recheck tree
and cache hashes before/after; the source/INI locations cannot be writable.

ActualLaunch exact serialized **evidence** fields:

```
{schema_version,verification_nonce,launch_authority_revision,launch_spec_sha256,
 subject_sha256,runtime,role,variant,source_revision,source_manifest_sha256,
 process_composition_sha256,classmap_sha256,packages_sha256,autoload_sha256,
 cache_sha256,primary,container_id,image_digest,executable,executable_sha256,
 sapi,argv,cwd,environment_sha256,ini_files_sha256,startup_profile_sha256,
 startup_audit_sha256,resolved_config_sha256,source_before_sha256,
 source_after_sha256,exit,stdout_sha256,stderr_sha256}
```

Every hash is derived by common code; all fields/types/presence are checked.
SAPI comes from the independently audited native executable binding, not a
requested expected string. The actual launch and audit together establish the
initial state of **this native product execution**; a separate collector is only
supporting audit evidence. Arbitrary native modules which make that implication
unprovable keep LA-2 blocked; do not infer equivalence from equal snapshots.

Evidence JSON is not a bearer credential. Only an in-memory object constructed
by this code in the current verifier epoch, bound to exact LaunchSpec/subject,
can enter contextual availability. A random nonce in supplied JSON provides no
authority. Direct calls reject supplied objects/dicts/foreign factories. Re-read
current immutable subject/config for every verify path; no cross-role, primary,
variant, image, config, cache or revision reuse. Native launcher and all audit/
manifest/schema bytes enter scanner identity. Existing `_SCANNED_SUBJECT` may
still reuse AST/declarations; it cannot reuse ActualLaunch or availability.

The separately named `scripts/hybrid/source-load-state.php` stays a tiny
diagnostic primary collector: no args, product load, named user functions/classes
or reset/restore. Exact response:

```
{schema_version:1,php_version:string,sapi:string,ini:{key:string|false},
 included_files:[string],user_functions:[string],user_classes:[string],
 autoloaders:int,wrappers:[string],extensions:[string],
 composer_files_guard:{present:boolean,type:null|string}}
```

INI keys are exactly auto_prepend_file, auto_append_file, opcache.preload,
opcache.enable_cli, opcache.file_cache, zend.multibyte, zend.script_encoding and
disable_functions. Classes include noninternal classes/interfaces/traits; guard
must be absent with null type. Strict types distinguish bool false from a string.
Validate sole included path as the fixed collector and complete stdout bytes.
Canonical state fingerprint excludes only included_files and sorts wrappers/
extensions; both included-file observations and complete stdout enter identity
separately. Existing reviewed prototype fingerprint is
`e14cfbd4adf24ad1de4979f8858c54b9b22e775a46109c8d10da7e868c32e8fa`;
it is tooling diagnostic evidence, not a product expected fingerprint. Changed
production schema/image/path requires reviewed recomputation. Missing, unknown,
malformed or drifting observation cannot grant startup or contextual availability.

The launch executes product PHP only for the explicitly required actual primary
behavior proof, never to discover functions/classes or derive names. All names,
targets, spans and possible availability originate in the offline AST. The
collector never includes product source. A failed/quarantined primary invocation
does not become a boot PASS: source availability conditional on reaching a site
and successful native include is distinct from application/bootstrap completion.

## 4. Inventory versus contextual availability; all verifier paths

`_analysis`, `scan`, `source_symbols` return only context-independent syntax/
declarations and pending cross-file lookup status. Never put contextual positive
lookup status into this reusable symbols map. `load_order` may describe the
canonical include relation and **eligible candidate** AST prefix, not availability.
Change its exact sidecar schema intentionally; no accepted owner annotation.

`verify_coverage` privately resolves the current builder subject and a real
registered invocation for its requested runtime/role. Without one, newly proposed
source lookup acceptance fails `SL_CONTEXT_MISSING`, including generic direct
calls with all old public parameters and calls with fake staged_composition.
With one, derive a separate ephemeral `availability[site_id]` from the actual
authority and current AST. Recompute this even when `_verified_symbols` is
reused. Do not add a caller `process_invocation`, `expected_sapi` or `loaded` flag.

`verify_staged_gate` keeps one reusable inventory scan, then independently derives
each role/variant's exact authority and contextual availability. Shared source
classifications may pass only if their new status is valid under **every**
required applicable invocation; one console witness cannot pass the http loop.
Current public coverage JSON remains exact `scanner/php_files/sites/classifications`;
there is no new resolution, whitelist bypass, nonloading fake or source-stage
relaxation. `verify_accepted_bundle`, `artifacts.verify(_closure=True)`, promotion,
and later reuse of accepted coverage must call the same contextual checks afresh.

The present single shared classifications map is an additional concrete limit:
a positive console artisan site does not justify evaluating that same positive
as an HTTP primary. Until a separately reviewed process-context coverage and
exclusive-primary reachability contract exists, the shared staged gate stays
pending for such a map. Do not invent an “other primary never executes” skip.
The initial extension delivers a real **site availability** positive in its
console invocation; it does not promise whole-stage/source acceptance. Final
closure must either prove every relevant context independently or explicitly
review per-context coverage plus absence of unregistered/upstream execution.
That work is a required follow-on dependency, not a metadata-only terminal goal.

## 5. Exact first-source witness and retained SL-D1 restrictions

Contextual witness, privately keyed by the existing physical lookup site ID:

```
{kind:prior_literal_include_function,launch_spec_sha256,actual_launch_sha256,
 subject_sha256,process_fingerprint,primary,include_site_id,declaration,prefix,caller_context}
declaration = {name,path,sha256,byte_span,availability:file_compile_function}
caller_context = {statement_span,sequence_span,statement_index,scope:file}
prefix = {sequence_span,statement_spans,sha256,allowed_operations}
```

The process fingerprint covers source revision/full source identity, runtime/
role/variant and process composition, actual primary, native image/executable/
SAPI/argv/CWD/complete environment/startup/config identity, classmap, packages,
autoload metadata, cache generation and launcher/audit identity. Bind actual
nonce/container/lifecycle separately; never recycle a fingerprint as a live token.

Audit the **entire** primary AST before first load. Only comments/empty statements,
imports/global namespace and exact `declare(strict_types=1);` with integer 1
are accepted, plus global native `define('LARAVEL_START', microtime(true));` with
exact positional/non-unpacked arguments. No alias/shadow, ticks/declare block,
assignment/constructor/attribute/call/branch/try/loop/handler registration/
goto or earlier load. Reject compile declarations elsewhere in primary.
The exact initial artisan CLI shebang is compiler metadata of its native primary;
no arbitrary InlineHTML/output is admitted. Validate it against immutable primary
bytes and PHP parser/main-file semantics, not a broad inline-HTML exception.

First load is a direct expression include/include_once/require/require_once of
__DIR__ concatenated with literal path pieces. Retain raw spelling and operator.
Check every original component before normalizing dot segments; missing/symlink/
escaped/URI/CWD/include_path/variable paths stay pending. Canonical target must
exist in the same full inventory with exact bytes. Lookup statement immediately
follows this load; evaluation before the selected call permits literal/__DIR__
operands and exact native dirname only. No body/default/attribute/nested/branch/
callback/transitive proof. Existing callback floor may use the same contextual
witness only after dispatcher/companion/producer/active-stage checks all pass.
Scanner may record a syntactically eligible literal callback as a candidate
relation without making its lookup available. Verifier must privately adjudicate
that relation before its audited_calls/runtime-producer check; it must not suppress
pending callback producers merely because a string candidate exists.

Target AST contains imports/empty/exact strict-types/global namespace and
unconditional function declarations only; no class/trait/include/return/
executable top-level expression. Other differently named functions are allowed.
Selected FQN has exactly one unconditional compile declaration; validate full
declaration bytes/span and native/name-resolution precedence. Bodies are not
executed or assumed pure. Constant/class/alias availability does not extend.

The witnessed include itself must have authoritative include resolution and
boot/active stage. Source dependent cannot hide behind inert/nonloading/classmap/
alias admission. `source-coverage.py` include acceptance must use this private
canonical relation while retaining safe_relative and exact raw physical sites.
Native precedence, namespace-shadow blocking, UTF8 capture, existing same-file
function/constants, named/unpacked callback exclusions and all inert-body gates
remain unchanged.

## 6. First genuine positive, precise negatives and implementation sequence

Reachable actual positive after LA-1/LA-2 approval: launch existing learning
owner-tree artisan directly under the registered **product console** native
startup; witness include `__DIR__.'/bootstrap/runtime.php'` and immediately
following `edufy_runtime_preflight(__DIR__)`. Actual scanner site
`fb16c90c2392eba7a6f027f599c2d740111609dcfb2631e3a51705f688f14fb3`,
byte span [242,265], current artisan SHA256
`295a74348942f571854f3544058942bfb2fa48d1a07909d214a5063e9c9086da`;
runtime.php SHA256 `ccc8e89fbca8ce02dc1eb61141011b214cef80b7a68f819ce9f9b18317639b90`.
Re-derive these at implementation; today's hashes are evidence, not future pins.
Observe normal boot or the expected quarantine/preflight failure before Composer;
a missing-function failure is never a positive. Assert the exact AST-backed
lookup positive separately from full coverage/boot acceptance. No product-primary
positive has been run at detail time.

Tests must assert the following specific reasons before execution of unadmitted
source, alongside both original SL-D1 and SL-D2 unchanged-disk counterexamples:

| Challenge | Required result |
| --- | --- |
| Generic direct verify, supplied launch JSON/flag, tooling collector reused | SL_CONTEXT_MISSING / SL_UNTRUSTED_LAUNCH |
| Same primary disk bytes and native snapshot; actual wrapper-changing prepend | SL_STARTUP_UNCOVERED; standalone missing function remains exit255 |
| Different role/SAPI/primary/argv/variant/revision/cache/environment/image | SL_CONTEXT_MISMATCH, fresh independent derivation required |
| HTTP/FPM, built-in server, fixed inert runner or upstream require | SL_STARTUP_UNCOVERED; CLI authority cannot apply |
| Omitted/unknown typed field, unknown INI file/extension/audit | SL_LAUNCH_SCHEMA / SL_STARTUP_UNCOVERED |
| Altered primary/prefix/declaration/site span, missing/escaped/symlink component | SL_SOURCE_DRIFT / SL_PREFIX_UNSUPPORTED / SL_INCLUDE_UNSAFE |
| Changed classmap/package/generated Composer metadata/collector/launcher | SL_SUBJECT_DRIFT / scanner identity mismatch |
| Staged shared-symbols or stale accepted bundle reuses prior actual object | SL_CONTEXT_MISMATCH; rescan reuse grants no invocation |
| Composer eager membership/order/preseed/reentrancy/cache returned loader | pending; metadata never means executed declarations |

No negative proof injects prepend or reset into the **accepted** product launch.
Separate unsafe standalone processes are explicit counterexamples only. Assert
no unexpected product autoload, callback, constructor, DB, network, serialization
or dispatch in pre-acceptance checks. A successful prefix's native constant/time
and compiler function registration are admitted; do not claim literally zero
effects or that arbitrary native I/O is universally instrumented.

Order: independently review this v3 and its missing authority extension → root
grants exact launch/startup detail/implementation paths → produce physical
quarantined owner tree and actual runtime image/startup audit → independently
accept LA-1/LA-2 → implement contextual witness and real console-site positive →
independent implementation review → explicit process-context coverage/HTTP startup
detail before all-process closure → remaining owner closure, 15 final trees and
112 actual boots. Diagnostics can precede LA-1/LA-2 but remain labelled unfinished.
No final source gate bypass, schema0 execution admission or circular “already
accepted artifact” premise is permitted.

Exact subsequent proposed production paths, each held for root lease:
`scripts/hybrid/source-scan.php`, `scripts/hybrid/source-symbols.php`,
`scripts/hybrid/source-coverage.py`, new `scripts/hybrid/source-load-state.php`,
new `scripts/hybrid/primary-launch.py`, new `scripts/hybrid/launches.schema.json`,
`scripts/hybrid/artifacts.py`, new `architecture/manifests/launches.json`,
new `architecture/authority/php-cli-startup-v1.json`,
new `scripts/hybrid/test-source-load-order.py`,
new `tests/Architecture/Runtime/SourceCoverage/LoadOrder/primary.php`,
`tests/Architecture/Runtime/SourceCoverage/LoadOrder/compile-target.php`,
`tests/Architecture/Runtime/SourceCoverage/LoadOrder/prepend-wrapper.php`,
`tests/Architecture/Runtime/SourceCoverage/LoadOrder/unsafe-prefix.php`.
The audit must be collected from the real chosen native image; no invented hash.
The first implementation needs no Composer projection/Kernel/domain/bootstrap/
source-manifest edit, apart from root's already required candidate pin refresh.
Process-context coverage or HTTP schema/runtime changes need a new explicit detail
and lease; none is hidden in this path list.

Keep existing fixed bytes: internal-symbols.php
`8d3ef3bda791ed5acfed1c74f5f1d9b2836cbe1b1e5da742bd3474ec9f7fc46e`;
entrypoint-runner.php
`e79e9ea2fe799f11b6a090f2f111ca2464a8c7a58e0b99e27ef8c9ffca0c47c6`.
Run existing scoped 13 callback/12 symbol/13 coverage/9 staged regressions after
implementation, plus new native-launch/authority negatives. No broad DB tests.

## 7. Actual detail evidence and research

`artifacts/A2/source-load-v3-detail/run-detail.py` executed all **19** prior real
startup/wrapper/primary-boundary cases without changing their PHP sources/argv:
17 diagnostic/standalone cases exit0; original SL-D1 wrapper and same-primary
wrapper prepend exit255. Wrapper names and target disk hashes remain equal in the
original mutation case. Eight unsafe prototype startups differ from its complete
schema-bearing fingerprint. All remain diagnostics, never accepted availability.
Historical native-prefix undefined-global warning is retained, not called clean.

Two additional actual target calls: unchanged internal-symbol collector exit0;
unchanged AST scanner with exact artisan/index/runtime/app bytes exit0, all four
parsed. Scan captures bytes using existing trusted UTF8-safe file protocol.
Three current preflight sites (artisan/index/app) remain exact-name availability
pending; no special accepted scanner/fixture flag was introduced.
Literal PHP/Compose argv, exits, complete outputs and hashes are
`detail-evidence.json`; scanner request/result are also in ignored owned scratch.
The original 19 review receipts are retained with hashes, not overwritten.
There were **0 product-primary executions and 0 covered product positives**.

New Perplexity query succeeded; raw result is research-perplexity.json. Primary
manual opens and their actual outcomes are research-primary.json; ini.core fetch
failed twice and is not presented as newly opened evidence. Historical Composer/
include/function research is reused honestly. Configuration selection, FPM pool
and per-directory/request settings establish why cross-SAPI reuse is unsound.
The newly verified CLI -r mode ignores prepend/append execution: the existing
scanner's -r capture is tooling, and must never stand in for a primary launch.
No further Composer research was needed.

Primary sources: [PHP configuration selection](https://www.php.net/manual/en/configuration.file.php),
[CLI invocation options](https://www.php.net/manual/en/features.commandline.options.php),
[FPM pool settings](https://www.php.net/manual/en/install.fpm.configuration.php),
[per-directory INI](https://www.php.net/manual/en/configuration.file.per-user.php),
[OPcache configuration](https://www.php.net/manual/en/opcache.configuration.php).

Written scope is only this detail, artifacts/A2/source-load-v3-detail/** and
ignored storage/hybrid/source-load-v3-detail/**, plus unavoidable exact helper-owned
storage/hybrid/a2-tooling/invocation-* receipts. No source edit, .env/DB/product
bootstrap/global Docker/commit/push. Existing runner and internal collector match
HEAD bytes; source hashes are recorded in detail-evidence.json.

**Ready independent review request:** audit the private actual-launch trust chain
and LA-1/LA-2 startup dependency, all direct/staged/reused rejection paths, genuine
artisan-console positive plan, original 19 target cases and exact future leases.
Acceptance of this detail is not acceptance of LA-1/LA-2 values, production
implementation, whole source closure, owner gates or A2.
