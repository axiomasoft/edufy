# A2 — closed contextual DI admission detail

2026-10-09. **CDA-R1/R2_CORRECTED_DETAIL_READY_FOR_FRESH_RECHECK; all source leases HELD.**
This is the technical dependency ND-R1, not another Notifications constructor
rewrite. Only this detail, `artifacts/A2/contextual-di-admission-detail/**` and
ignored `storage/hybrid/contextual-di-admission-detail/**` are authored. No product
source, framework, helper, manifests, DB, .env, network, native boot, commit or
push was changed. Existing Notifications 30/22/24 maps and independent 1011
consistency checks retain their narrow meaning. This detail grants zero source
paths and does not claim full A2/source closure.

## Observed boundary and supported runtime

Actual PHP8.5.8 `new App\Runtime\RuntimeApplication(basePath, selection)` was
constructed with the four real Laravel base providers. No bootstrapper,
configuration loader, owner provider, owner method, ORM or Artisan was run.
`ReflectionMethod(resolvePrimitive)->getDeclaringClass()` is real
`Illuminate\Container\Container`. A name factory on `$value` ran once before
a union default. This is actual RuntimeApplication mechanism evidence, not native
launch authority. Its receipt is deliberately a minimal mechanism fixture passed
to the public RuntimeSelection constructor; it is not a preflight-accepted build.

Original independent nine cases remain byte-preserved in the recheck directory:
three RED `$drivers/$accounts/$container` counterexamples and six controls.
`inputs.json` pins those exact files/results, not copied or relabelled GREEN.
Their plain Container evidence remains valid; a standalone Container is outside
the closed product runtime and receives no promised protection. Direct caller
`new`, manual factory invocation or arbitrary PHP effects before a controlled
runtime entry are also outside this technical contract. Explicit supplied real
objects retain identity; their earlier construction is not attributed to DI.

## CDA-1: finite version-1 grammar

Add precisely one new composition record kind `di_context`; no namespace grant.
Supported selector is exactly a named constructor parameter `$name` of an
explicit local target FQN. Factory is an explicit local static method, invoked
through a Closure minted privately by the runtime. Provider code calls only
`$app->registerContextual('di.context.<runtime>.<stable-slug>')`; it supplies no
Closure, implementation, target, parameter or capability. An initial runtime may
have **zero** such records. Unknown contextual factories remain unavailable.

Version1 rejects: raw `when/needs/give`, `addContextualBinding`, `giveTagged`,
`giveConfig`, dynamic arrays of targets, FQN/type contextual bindings, variadic
selectors, target/parameter aliases, Closure/object/string implementations from
callers, arbitrary registration IDs, contextual attributes/handlers/after hooks,
Bind/BindWhen conditional class resolution, SelfBuilding target contexts, and
late registration/replacement/removal. Existing unbound FQN local helpers,
ordinary registered bindings, local defaults, named `makeWith` values and direct
real `new` remain under their existing contracts. Existing owner business
admission remains in owner methods. No owner namespace or all-owner capability
check is inserted into Kernel.

A rejected grammar path throws `CapabilityUnavailable` operation
`runtime.di.contextual.registration` (owner runtime, reason
`contextual_path_not_admitted_v1`) **before** a caller-supplied factory is stored
or executed. This capability is permanently unavailable for raw paths; it is
not an owner business capability. Valid registration never tests the business
capability: a pending binding may be installed inertly. Its internal wrapper
calls `CompositionManifest::requireOperation(record)` before loading/resolving
or invoking the factory. An unavailable record throws its exact factory
operation capability envelope with zero factory effects.

## CDA-2: exact record and immutable attribution

Record required fields retain the existing common composition fields
`id,a1_ids,kind,processes,provider,target,source,disposition,capability,depends_on`.
`kind=di_context`, `target` is canonical exact constructor class FQN, `provider`
is an enabled exact provider record, `disposition=active|pending_capability`;
`capability` is mandatory nonempty for both, and names this factory invocation
rather than fabricating an owner-wide gate. New required fields are:

- `parameter`: exact identifier without `$`; nonvariadic existing parameter.
- `selector`: constant `parameter_name`; `lifetime`: constant `invocation`.
- `factory`: object with only `class,method,source`; class/method are exact local
  FQN/public static method, and source has `path,sha256,symbol,start_line,end_line`.
- `target_source`: same exact source descriptor for target and its constructor.
- `registration_source`: same exact descriptor for the provider method containing
  the literal `registerContextual(record-id)` site; source above equals this
  descriptor's path/hash (existing source fields retain their present shape).

All descriptors refer to normalized relative paths in the accepted source index,
not a ReflectionFunction file/line alone. Compiler joins owner/role/provider,
record and source hashes; validates exact AST symbols/spans, method static/public
arity exactly one RuntimeApplication argument, parameter name/order/type/default
fingerprint, excludes variadic/SelfBuilding/DI attributes, and rejects duplicate
`(runtime,process,target,parameter)` including overlapping roles. Factory return
must satisfy actual PHP parameter type; mismatch remains a real TypeError.
No foreign class_exists/autoload is used to validate records: indexed AST symbols
are authoritative before runtime Reflection of already admitted local bytes.
`a1_ids` uses an existing witnessed registration ID or an empty list for a new
prospective registration, never invented historical A1 coverage.

Factory source, target source and literal registration site are committed
immutable input pins in the composition/cache receipt. Provider membership alone
is insufficient. Runtime registrar accepts only current `RegistrationScope`
provider equality, exact source-backed immediate call site verified against the
indexed token/AST literal site and its caller method, enabled record and selected
runtime/process/revision/source-index equality. Evaluation of arbitrary PHP
before that call is outside the contract and remains source/LA2 authority work.
New `RegistrationScope::phase()` records register/boot/callback; only register
phase permits a new record. Deferred provider registration is permitted once,
in its real register scope, before that provider's first contextual lookup.

## CDA-3: runtime interception and lifecycle

Implement common `ContextualAdmission` owned once by final RuntimeApplication.
Construct it before `parent::__construct`; validate receipt records without
loading targets/factories. Expose no mutable setter, record array or wrapper.
Registrar commit creates exactly one private wrapper per pair and stores the
same Closure object in an internal ledger and inherited public contextual map.
No fallible work follows the map/ledger commit. Duplicate registration fails
rather than replacing or silently returning. A wrapper captures only immutable
record ID and application identity; it revalidates ledger/receipt/role and calls
requireOperation on **each invocation**, including recursive resolution/reuse.
It invokes the factory static method only after admission and source identity.
No factory result or availability decision is cached. A returned Closure is a
value; the constructor does not evaluate it. Owner method admission still applies.

Override `when` and `addContextualBinding` to reject raw paths unconditionally;
registrar uses a private parent-call installation method inaccessible to provider
code. Public Container `$contextual` cannot be made private in a child. Therefore
registration sealing alone is insufficient: at every controlled `resolve`,
`build`, `call`, `getContextualConcrete` and `findInContextualBindings` entry,
compare the **whole** contextual map and contextualAttributes map against the
private ledger with strict array/Closure identity before any parent action.
Reject extra/missing/changed keys or wrapper, even for another target. Both
lookup overrides are required: resolveClass default logic calls
findInContextualBindings directly. Empty maps preserve defaults. Lookup must
also require context target/selector canonical aliases equal their recorded
strings; any changed alias is rejected before use. Alias addition affecting a
recorded target/selector is rejected at mutation too; unrelated existing aliases
retain their normal behavior. Direct build has no beforeResolving event, but
these entry/lookup guards still run before primitive unwrapIfClosure.

`resolveDependencies` keeps parent ordering: supplied named overrides are used
without invoking a factory, even if its capability is unavailable. This is why
blanket construction/owner gates are wrong. Target class aliases through make
are supported only when canonical target remains unchanged; aliases *for a
context target* are unavailable v1. Direct build(alias-string) keeps Laravel's
usual class reflection error; this contract does not invent build alias support.
Direct make/makeWith/type bindings funnel through guarded resolve/build/lookup.
Constructible local named types do not need a di_context record.

Attribute paths require rejection before `ReflectionAttribute::newInstance`,
not only after callbacks. Override whenHasAttribute, afterResolvingAttribute,
resolveFromAttribute and fireAfterResolvingAttributeCallbacks. Reject contextual
attributes/registered after handlers using exact indexed class identity without
attribute construction. Reject Bind/BindWhen in resolveConcreteFromAttributes
before instantiation/condition Closure. Ordinary proven inert non-DI metadata
may pass; unknown attribute paths remain unavailable pending explicit source
classification. Use closed index classification, not autoloading is_a probes.
This detail does not promise compatibility for arbitrary framework attributes.

Before parent build/call, inspect the exact indexed constructor/callable attribute
names and reject unsupported names without ReflectionAttribute IS_INSTANCEOF.
Laravel Util uses getAttributes(ContextualAttribute::class, IS_INSTANCEOF),
which can autoload attribute declarations before resolveFromAttribute. Therefore
resolveFromAttribute alone is not the earliest source/attribute guard. Override
resolveDependencies to check every reflected parameter name against the already
validated index before delegating, without IS_INSTANCEOF or is_a autoload.

Container::call pushes a class onto buildStack; BoundMethod does not call
resolvePrimitive for union/default parameters. It uses named supplied values,
attributes, named-class make, or defaults. Its resolveFromAttribute and
fireAfterResolvingAttributeCallbacks calls therefore hit the same rejection.
Direct BoundMethod::call retains virtual resolveFromAttribute/after hooks but
bypasses the runtime call precheck and can reach IS_INSTANCEOF first. Thus raw
static BoundMethod::call sites are **unavailable** in the admitted source grammar
v1 (source scanner rejects them before release); this is not a runtime promise
to intercept that static function before attribute autoload. The prototype
static BoundMethod attribute case uses an already declared fixture attribute
and proves only the later virtual-hook constructor rejection. Framework
BoundMethod called inside guarded RuntimeApplication::call is supported. Method
binding callbacks retain their existing source-provenance contract and cannot
register a context. Raw BoundMethod with a plain Container has no guarantee.
Do not rewrite vendor BoundMethod or copy its business-independent resolver.

Direct build(Closure) is an unsupported unregistered invocation: reject before
execution. **Do not indiscriminately reject all Closure builds**: ordinary
framework/owner registered binding factories are existing supported recipes.
During resolve, an internal per-invocation stack authorizes only its exact
existing source-admitted binding Closure identity for parent build; direct
Closure callers cannot mint that permission. The concrete finite technical recipe ledger and private single-use permit API are
specified in the CDA-R2 correction below. Existing framework/kernel composition
fragments have zero binding records; they are not permission authority. Source
implementation must demonstrate real base-provider resolution and restored stack
in finally; the small standalone prototype's stronger Closure rejection is only
a negative mechanism and is not a drop-in RuntimeApplication patch.

Seal current maps at end of each provider registration; deferred records are
added only once through the registrar. Mutation methods flush/forget/remove/
offsetUnset cannot erase ledger authority: reject if they affect a context or
its alias; entry comparisons still catch direct table writes. An unchanged old
wrapper cannot be transferred to another application: wrapper checks application
identity. Object reuse invokes no new contextual factory; existing owner method
admission remains responsible for cached/supplied object operations. No source
loading, callback or operation may run after a rejected admission envelope.

Trace fields for each registration/invocation/rejection are exactly
`record,phase,runtime,process,revision,provider,registration_phase,target,
parameter,selector,factory_class,factory_method,registration_source,factory_source,
target_source,source_index_sha256,capability,disposition,reason,sequence`.
Record source descriptors contain immutable hashes; log no arguments/objects.
Snapshot compares public tables to committed ledger before publishing; traces
are evidence, not admission authority. Invalid caller IDs produce a technical
rejection record without fabricated factory/provider attribution.

## CDA-4: exact future common envelope and owner followups

A later exact integrator lease, after separate detail PASS, may contain only:
`app/Runtime/RuntimeApplication.php`, new `app/Runtime/ContextualAdmission.php`,
`app/Runtime/CompositionManifest.php`, `app/Runtime/RegistrationScope.php`,
`app/Runtime/CompositionTrace.php`, `scripts/hybrid/composition.py`,
`scripts/hybrid/composition.schema.json`, `scripts/hybrid/test-composition.py`,
`scripts/hybrid/source-scan.php` (only contextual/static-BoundMethod/attribute
site classification; not a new full DI audit),
and new scoped `tests/Unit/Runtime/ContextualAdmissionTest.php` (or existing
composition test location selected by integrator). The exact CDA-R1/R2 correction envelope below supersedes this initial ten-path
proposal; schema, source acceptance consumers, pre-Composer hash join and finite
technical recipe inputs are required dependencies, all still HELD. Selected owner fragments
and aggregate generated composition/source-index/cache pins require separate
exact leases; compiler must keep all source states pending. No Kernel business
map, Composer/vendor edit or owner source edit is included. No current di_context
records are presumed. Existing seven Common exports/contracts23/Kernel49 remain.

Compiler validation IDs: CDA-C01 unknown grammar, C02 hash/span/method mismatch,
C03 foreign source, C04 provider/role mismatch, C05 duplicate pair, C06 parameter
fingerprint, C07 unknown capability, C08 alias/attribute/SelfBuilding unsupported.
Future implementation acceptance IDs: CDA-I01 raw registration rejection before
factory, I02 direct build primitives, I03 makeWith named real identity, I04 map/
alias tamper, I05 attribute constructor/after/BindWhen denial, I06 wrapper source/
provider admission, I07 deferred and duplicate/reentrant lifecycle, I08 repeated
availability check/application identity, I09 BoundMethod virtual paths, I10 real
RuntimeApplication base-provider registered Closure and default/local helper
compatibility, I11 native selected runtime/receipt authority. I11 depends on LA1/
LA2 and is not claimed by this detail fixture. Exact evidence is required before
implementation acceptance, even when a prototype has the same case name.

Bounded Academy/Government applicability was separately executed: actual current
CreateAdHocSession `$schools` and GovernmentEvents `$events` factories both run
before their union defaults in real RuntimeApplication; unbound actual owner
constructors remain inert with null defaults. Prototype raw registration rejects
those exact owner targets before factory effects. Owner methods/providers were
never invoked. Their accepted earlier replay suites remain accepted for their
previous scope; those suites did not cover parameter-name factories. Followups
are only these two constructors with `$schools/$events`, named supplied real
values, and one recorded/default local branch under implemented runtime guards;
no rerun of all owner suites or whole-source GREEN. Notifications three exact
keys must be rerun through the implemented actual runtime plus the six controls;
its source lease remains held until common detail/implementation authority is
accepted. ND-H1–H4, LA1/LA2, B5 audience/channel gaps, framework preconnection,
all15 source states, 112 boots and A2 remain independent open work.

## Executed probes and limitations

Original nine-case RED is pinned in inputs.json. Own PHP8.5.8 main probe exit0:
21 prototype cases + one actual RuntimeApplication RED. Separate owner probe
exit0: six cases (two actual RED, two actual null defaults, two prototype early
rejections). A separate two-case named-real probe exit0 preserves the identity
of a real RuntimeApplication supplied as the real Container contract, through
actual RuntimeApplication makeWith despite a registered name factory (effects0),
and through the prototype. Total own executed cases30, plus the retained original
nine. Finite record grammar and control points are also in contract.json. `prototype.php` is a finite mechanism sample with fixture-specific
record validation. It does not implement compiler/source-index authority,
RegistrationScope phase, real CapabilityUnavailable envelope, full attributes,
framework Closure permits, deferred registration or a native preflight. Its
fixture provider/availability fields are intentionally writable and **must not**
be copied as authority into product source. Exact product requirements above
are not represented as executed implementation acceptance.

The readonly helper was imported unchanged; effective Compose config was
validated before all three up: one pinned tooling image, readonly root/checkout,
network none, no ports/DB, /tmp tmpfs, only exact task output and invocation
paths writable. Owned down exit0 for all three invocations; exact argv/config/output
hashes are in terminal-result.json. No global Docker/network was queried.

Finalization first exited1 because its post-down scoped Compose query omitted
the helper interpolation environment; the corrected query used the same bounded
UID/GID/output variables and exited0 with no container IDs. Two file-write
commands were blocked by security.safe-dirs before execution (one proposed exact
owned log-directory deletion; one contained that deletion wording only). No
directory deletion was performed. All three owned Compose resources are absent; exact
ignored invocation logs and an empty task scratch directory are retained for
review, with their paths/hashes in terminal-result.json.


## CDA-R1 correction: exact member audit and release consumer

The preserved pre-correction author snapshot is
`artifacts/A2/contextual-di-admission-correction/prior-author-detail.md`, SHA
`fc4f41d210323baa1db86521ed3a06eac3dfabf1dbc3505d9d68bd9eb1576aed` from
commit `ed0903e0`. The independent report is unchanged. These correction clauses
supersede the earlier class-only scanner/source-envelope and unspecified Closure
permit paragraphs; they do not change the finite contextual grammar or any
previous actual RED result.

Keep the existing five-field `sites` records intact. Add required top-level `di`
to the scanner output and persisted source coverage. `_analysis` accepts exactly
`php_files,sites,symbols,di`; `symbols` keeps its current exact v1 keys. Persisted
coverage accepts exactly `scanner,php_files,sites,classifications,di`. Neither
`accepted` nor a caller-supplied safety disposition exists. The new closed
`source-di.schema.json` defines `di` with exactly
`schema_version,files,members,registrations,attributes,guard_bridges`:

- `schema_version=1`; `files` is exact relative PHP path → content SHA256,
  equal to fresh `php_files` hashes. All spans are half-open byte offsets into
  those bytes; parse uncertainty fails before admission.
- `members` is a map by SHA256(canonical complete site) with exactly
  `path,sha256,call_span,enclosing_symbol,dispatch,static_class,member,site_ids`.
  `dispatch` is `static_call|static_callable|dynamic_static|instance_di`.
  `static_class`/`member` are resolved strings or null, never guessed names.
  `site_ids` joins the existing class/string sites. Static method calls capture
  the whole AST call, not merely its class Name token. NameResolver resolves
  imports/group imports/FQNs; lexical `self/parent` resolves only from exact
  indexed class ownership. `static`, dynamic class/member, callable arrays,
  first-class callable and forward/call-user dispatch without an exact closed
  source proof remain unavailable. Scanner must emit their unresolved record,
  never omit it. This narrow prototype executes literal StaticCall parsing;
  static callable/instance provenance belongs to the listed held implementation.
- `registrations` is a map by exact literal registration-site identity, with
  exactly `path,sha256,call_span,enclosing_symbol,api,receiver,record_id,abstract,
  concrete_kind,concrete,closure_witness,relay_sites`. Context registration has
  literal `record_id`, null ordinary binding fields and exact receiver `$app`/
  `$this->app` provenance. Ordinary bindings have null `record_id`, canonical
  literal abstract, `closure|class`, exact class concrete or null for Closure.
  Dynamic IDs/keys/receivers are recorded unresolved and cannot register v1.
  `relay_sites` names exact inherited singleton/scoped/bind relay sites; it is
  checked against fresh AST, not a namespace exception.
- `attributes` is a map with exactly
  `path,sha256,symbol,scope,parameter,ordinal,identity,attribute_span` per record.
  Scope is `class|method|parameter|property`; parameter is null outside parameter
  scope. Exact resolved attribute identity is collected without loading it;
  declaration order and spans are part of the digest. Parameter fingerprints
  from CDA-2 retain name/order/type/default/variadic identities. A finite compiled
  field-metadata classification proves ordinary non-DI metadata; unknown
  identities, Bind/BindWhen, ContextualAttribute implementations, handlers and
  SelfBuilding remain unavailable. Runtime consults this index before
  IS_INSTANCEOF, class_exists, is_a or attribute construction.
- `guard_bridges` contains exact source-backed relations, not author claims:
  guarded `App\Runtime\RuntimeApplication::call` entry → inherited
  `Illuminate\Container\Container::call` → its BoundMethod call site, plus
  every required precheck/lookup/attribute override descriptor from CDA-3.
  Each descriptor has `path,sha256,symbol,byte_span`; bridge relation also has
  `entry,callee,static_site_id,guard_descriptors`. Validation requires the
  implementation descriptors and actual guard acceptance suite. Current
  unpatched RuntimeApplication has no such accepted relation and stays RED.

Add `scripts/hybrid/source-di.py` with concrete APIs:
`verify_di_admission(root, analysis, selected, recipes, *, _context)` and
`derive_role_policy(analysis, selected, recipes)`. `_context` is a private
immutable `SourceAdmissionContext` created only in source-coverage after its
fresh `_analysis`; it binds exact staged inventory, scanner identity, native
inventory, runtime, role and selected canonical process/records digest. It is
not serializable, not a public bool/token field, and never supplied by a provider.
`selected` must equal the independently derived structural compiler projection
for that runtime/role, not arbitrary receipt JSON. Extract a pure
`composition.py::compile_structure_inputs` from the existing
`compile_documents` structural work to avoid recursively calling accepted-bundle
verification; both use identical existing manifest/fragment validation. Direct
verification derives this projection afresh. Staged verification already has a
canonical projection and must compare it against those source inputs before
minting its context. A direct verifier without runtime/role/canonical inputs
cannot accept protected DI sites. Missing inputs fail, rather than returning a
class-only source success.

`source-coverage.py::verify_coverage` invokes `verify_di_admission` after exact
fresh scanner/native equality and before callback producers, classmap/package
attribution, inert proof execution or `source_coverage_verified`. Its direct
path always rescans. Its `_verified_scan/_verified_symbols/_verified_native`
path is reachable only with the existing `_SCANNED_SUBJECT` identity and the
matching internally constructed selected-role context; supplied scans or cached
symbols alone fail. Extend its private argument tuple with `_verified_di` and
`_di_context` only as an all-or-none tuple tied to the same fresh analysis.
`verify_staged_gate` creates that analysis once and a separate derived context
for **every actual selected process**, invokes the same consumer per role before
`staged_source_verified`, and never uses a successful other-role result.
`source_symbols()` is inventory only; importing/reusing it cannot skip this
consumer. CLI `verify`, artifact verify/promotion and accepted-bundle replay all
continue through these guarded consumers. No caller override or permissive
optional verifier is added.

The DI consumer rejects raw `BoundMethod::call` regardless of ordinary same-owner,
package or classmap attribution, load stage or a self-rehashed coverage edge.
`getCallReflector` is a different member and retains ordinary source classification;
its name does not confer permission on a `call` site. Unsupported unresolved
static dispatch is unavailable until a separate finite proof exists. The one
vendor `BoundMethod::call` site inside Container::call is supported only by the
exact guard relation above, validated Container bytes/call span and implemented
RuntimeApplication entry guards. A direct application static call has no such
relation even if its callback currently has no attributes. Vendor namespace,
Reflection line, namespace/classmap membership and an `accepted` field cannot
supply that relation. Field metadata and local/default/named branches are
preserved by exact identity classification, not blanket attribute rejection.

Add required process `di_admission` object to `composition.schema.json` and
compiler projection, exactly `schema_version,audit,policy_sha256,recipes_sha256`.
`audit` has `path,sha256` and points to generated `runtime/di-admission.json`;
that complete role-neutral audit hashes actual PHP bytes, members, attributes,
registrations and guard descriptors. `policy_sha256` hashes the freshly derived
role policy (selected provider/record IDs and finite permitted recipes).
`recipes_sha256` pins the technical recipe manifest. The audit excludes process
composition/cache hashes, avoiding a digest cycle. The final selected
`{process,records}` digest includes this object, as bootstrap/runtime.php already
computes it; `CacheIdentity` already compares runtime/process/revision and that
selected composition digest. Do not add a second flag claiming index verification.

Before Composer use, bootstrap/runtime.php must require the exact audit path,
file inventory inclusion, source descriptor hashes, role policy and recipe
pointer equality under the existing artifact/process hash checks. This is a
standard-library digest join, not an AST verifier or LA2 authority. Cold and
cached selected roles use the same preflight join. Cache replay must additionally
match the existing identity fields and the process digest containing di_admission;
a cache with correct payload hashes but another role/recipe/audit/process digest
fails before PHP cache inclusion. Runtime admission rechecks its immutable
selected audit/policy once before parent application construction and the exact
maps/record/permit identities at each controlled entry. Production release still
requires fresh staged AST verification and existing LA1/LA2 authority; these
prototypes cannot mint that authority.

## CDA-R2 correction: finite existing recipes and private permits

`framework.json` and `kernel.json` have zero binding records. Do not reinterpret
observational CompositionTrace entries as grants or invent owner registrations.
The proposed technical input is
`architecture/composition/runtime-di-bindings.json`, separately held, with exact
schema `schema_version,recipes`. Each recipe contains only
`id,abstract,api,concrete_kind,concrete,lifetime,provider,phase,roles,source,
call_span,enclosing_symbol,closure_witness,relay_sites,replaces`. `provider` is
an exact enabled provider record, or the special indexed constructor identity
`Illuminate\Foundation\Application`/`App\Runtime\RuntimeApplication` for
base/common initialization, never a namespace. `phase` is
`base_bindings|provider_register|runtime_init`; roles are intersected with the
actual canonical selected process/provider presence. `source` is `path,sha256`.
`closure_witness` is null for a class recipe; otherwise has exact closure AST
byte span/hash, parameter/capture fingerprints and lexical enclosing symbol.
Reflection source/lines only corroborate this witness after capture. They alone
cannot admit a Closure. `replaces` names exactly one predecessor recipe or null;
replacement order/roles/abstract must match, with no resolution of that abstract
before its declared replacement. No recipe is owner capability availability.

The executed scanner inventories **18 actual existing recipes** (the machine
inventory is `finite-existing-recipes.json`; it is a detail artifact, not an
installed production manifest):

- Application::registerBaseBindings: `Illuminate\Foundation\Mix` class wrapper
  (shared), `Illuminate\Foundation\PackageManifest` Closure (shared).
- EventServiceProvider::register: `events` Closure (shared).
- LogServiceProvider::register: `log` Closure (shared).
- ContextServiceProvider::register: `Illuminate\Log\Context\Repository` class
  wrapper (scoped), `Illuminate\Contracts\Log\ContextLogProcessor` Closure
  (transient).
- RoutingServiceProvider's eight exact register helpers: `router`, `url`,
  `redirect`, `Psr\Http\Message\ServerRequestInterface`,
  `Psr\Http\Message\ResponseInterface`,
  `Illuminate\Contracts\Routing\ResponseFactory`,
  `Illuminate\Routing\Contracts\CallableDispatcher`,
  `Illuminate\Routing\Contracts\ControllerDispatcher`. All are Closure;
  PSR request/response are transient, other six shared.
- RuntimeApplication::__construct: replacement PackageManifest and router
  Closures, `Illuminate\Foundation\Bootstrap\LoadConfiguration` →
  `App\Runtime\LoadRuntimeConfiguration` class (transient), and
  `App\Runtime\Auth\PrincipalResolver` →
  `App\Runtime\Auth\UnavailablePrincipalResolver` class (shared).

These are recipes already present in actual source. Runtime captures the
**original Closure object** at its legitimate registration; serialized recipe
JSON never contains or fabricates that identity. Two declared replacements retire
only their predecessor identities. A former Closure, cloned/rebound Closure or
other application Closure cannot acquire a permit. Nested closures returned or
stored inside the events Dispatcher (queue/transaction resolvers) are not binding
factories: this ledger neither invokes nor grants their operations. Callback,
extender, listener, afterResolving and owner business admission remain their
existing separate source contracts; B1 queue remains unavailable. Constructor/
provider registration may preserve those existing callbacks, but callback phase
cannot install new binding factories under this finite ledger.

Add `app/Runtime/BindingAdmission.php` and its schema-backed immutable recipe
index. RuntimeApplication owns a private object writer key created before parent
construction. RegistrationScope receives it at construction and changes its writer
API to `run(object $key, string $identity, string $phase, callable $callback)`;
key identity must match before push. Runtime retains the sole key privately;
public `current()` and new `phase()` remain read-only. A caller cannot spoof
provider scope by calling the currently public run(provider, callback). Existing
runtime register/boot/scopedCallback call sites pass the private key; their phases
are distinct and stack restoration is in finally. Only exact enabled provider
register entry or the indexed base/common constructor entry may enter a binding
registration phase. Deferred providers use the same exact register scope once;
boot/callback/force-replacement paths cannot mint a registration witness.

RuntimeApplication overrides `registerBaseBindings` to establish the exact base
phase around the unchanged parent recipe calls, and wraps its own four existing
post-parent registrations in `runtime_init`. Override `bind`, `singleton`,
`scoped` before inherited mutation (scoped adds a scopedInstances key before
bind); internal relay must match the scanner's exact singleton/scoped→bind chain.
Reject raw Closure abstract/return-type binding before bindBasedOnClosureReturnTypes.
`bindIf/singletonIf/scopedIf`, direct `offsetSet` factory, rebinding replacement,
`extend` factory substitutions, dynamic key/class recipe and unlisted registration
sites remain unavailable v1 unless separately specified; an inherited early no-op
must not evade validation. Existing `instance` objects are values, not admitted
Closure factories; an instance for a recorded recipe must have exact ordinary
instance-source provenance before caching can return it. No flag supplied by a
bind/build caller grants permission.

Concrete internal APIs (writer-key checked, never provider exposed):
`BindingAdmission::prepareRegistration(key, scope, abstract, concrete, lifetime,
callWitness)` validates recipe/phase/provider/role/staged bytes and returns a
private RegistrationTicket. `commitRegistration(key,ticket,originalClosure)`
records strict Closure identity/abstract/lifetime once; `abortRegistration` drops
only an uncommitted reservation. `RuntimeApplication::getClosure` may mint the
ordinary string→class wrapper only inside that exact ticket; it pins the inherited
Container::getClosure implementation and captured abstract/concrete, records its
original object and excludes source/Reflection-based direct acquisition. Complete
validation/reservation precedes dropStaleInstances or rebinding effects. Publish
ledger and binding table together; if the parent relay throws before commit,
restore the exact prior table/scoped registration state. Declared replacements
must still be unresolved, avoiding execution during rebound. Validate final whole
binding table against committed identities before exposing it. No partial permit
survives failure. The existing isolated `Modules/Files/tests/a2-composition.php`
fixture constructs RegistrationScope at line81 and writes it at lines117/119/221.
Its explicit future test-only adaptation must create and retain its own fixture
writer key and pass register/boot phases. It obtains no RuntimeApplication writer
key. That exact mechanical test fixture lease is separately HELD; this does not
require reimplementing Files or rerunning its unchanged owner behavior here.
There is no unauthenticated backward-compatible run(provider, callback) overload.

`BindingAdmission::enterResolution(key,canonicalAbstract,parameterFrame)` returns
a private resolution frame (sequence, app identity, selected identity, recipe,
Closure object, consumed=false); `leaveResolution(key,frame)` pops the exact top
frame in finally. The guarded override surrounds parent Application::resolve;
canonicalization uses the actual Laravel alias resolution before choosing the
recipe. The parent build's immediate caller must be the exact indexed
Container::resolve build-call site and the top frame's canonical recipe Closure.
`claimBuild(key,frame,closure,callerWitness)` checks whole tables, source/role,
app identity, frame sequence and strict Closure identity, and marks it consumed
**before** parent build executes. `finishBuild(key,claim)` clears only that exact
claim in finally. The direct caller of build(Closure) cannot mint a frame/claim
and is denied, including a caller holding the original getBindings Closure.

Use the immediate trusted parent-build call relation as well as frame identity:
a beforeResolving callback inside an outer resolve must not spend its pending
permit by manually calling build. Once inside a factory, its consumed frame
cannot authorize manual self/cross-Closure build. A legitimate nested make enters
a new frame, obtains its own one-shot claim and restores the outer frame. Aliases
for ordinary binding keys resolve to the recorded canonical key; alias cycles/
changed canonical recipe identity reject before effects. Shared/scoped instance
reuse verifies exact recipe/table identity and returns its already created value
without another factory claim. Cached object operations retain owner admission.
Restore resolution permission stack, parameter overrides and buildStack depths
in finally, including exceptions where inherited Container::resolve otherwise
leaves its `$with` entry. Duplicate/missing/stale/role mismatch/unknown factories
fail before new factory effects. Every permission decision is internal; trace
source/line and public binding tables are observations checked against authority.

## Corrected prospective envelope, executed checks and pending authority

All paths below require a fresh independent significant-detail PASS and an exact
integrator lease; none is granted by this document:

1. Existing runtime paths: `app/Runtime/RuntimeApplication.php`,
   `CompositionManifest.php`, `RegistrationScope.php`, `CompositionTrace.php`;
   new `ContextualAdmission.php`, `BindingAdmission.php`, `SourceDIAdmission.php`.
   SourceDIAdmission loads the closed audit/recipe/role index before parent
   construction; it never marks source accepted. `bootstrap/runtime.php` needs
   only the pre-Composer digest/selected-role join above. CacheIdentity's existing
   selected composition digest is sufficient; no speculative new cache key.
2. Compiler/input schema: `scripts/hybrid/composition.py`,
   `composition.schema.json`, `test-composition.py`; new
   `architecture/composition/runtime-di-bindings.json` and
   `scripts/hybrid/runtime-di-bindings.schema.json`. This is an exact technical
   recipe input and source/input-projection dependency, not owner business data.
3. Source consumer/schema: `scripts/hybrid/source-scan.php`,
   `source-coverage.py`, `source-coverage.schema.json`; new `source-di.py`,
   `source-di.schema.json`; tests `test-source-coverage.py`,
   `test-staged-source-gate.py`, new `test-source-di.py`. Existing source-symbols
   v1 keys stay unchanged; scanner identity must include hashes of the new
   verifier/schema/recipe input in its version fingerprint, not a safety flag.
4. New `tests/Unit/Runtime/ContextualAdmissionTest.php` and
   `BindingAdmissionTest.php` prove actual implemented runtime guards, original
   nine regressions, base-provider construction/registration/declared replacements,
   source rejection before autoload and permit cleanup. Focused runtime tests
   must use isolated no-DB targets; no all-owner/native audit is implied.
5. Separate exact build-projection lease is needed for the limited
   `scripts/hybrid/artifacts.py` audit/recipe-input hashing and generated
   `runtime/di-admission.json` inclusion, and affected explicit artifact/source
   manifest entries. The newly integrated target-helper v3 is unrelated authority
   and must be preserved. Aggregate generated composition/source indexes/pins,
   owner fragments/providers and Notifications source remain separately HELD.
   Separate test-only caller adaptation: `Modules/Files/tests/a2-composition.php`
   (one scope constructor and three writer calls), with its existing isolated
   command after implementation. No Files product/provider source is included.

Own final target ran PHP8.5.8: **81 ledger cases + 67 source verifier cases**.
Five prototype roles each exercised real events/log/PackageManifest factories,
Context Repository scoped string wrapper, nested make, shared alias identity,
direct original Closure denial, unknown/duplicate registration, self/cross permit
misuse, exception cleanup, local/default/named/helper branches, controlled parent
Container::call and binding substitution. Extra cases cover stale audit, missing/
duplicate recipe, unknown role, forged provider and the **unmodified actual final
RuntimeApplication** resolving its real events binding. The four Notifications roles and Community realtime role are the exact catalog
applicability; the prototype selector derives that finite pair relation. Its constructor fixture is
not a preflight-accepted receipt, and its observation is not protected product
implementation. The ledger prototype uses actual parent Application and four
actual base providers, but intentionally overrides runningInConsole to false to
avoid context environment hydration; no native boot/provider boot/config/owner
operation ran. It does not implement the two actual RuntimeApplication replacement
recipes, production writer tokens or full compiler authority; those remain
required actual implementation checks, not hidden compatibility claims.

The own offline AST scanner parsed the exact six framework/common files plus
runtime/fixture files (never executed source fixtures), distinguished imported
BoundMethod alias `call` from `getCallReflector`, and recorded dynamic class/member
forms and exact field/parameter attribute identities. OwnSourceVerifier freshly
rescans each direct call; staged/reused paths share only its private fresh analysis.
All five applicable roles × cold/cached identity variants × three APIs reject raw static
source and preserve the exact Container bridge grammar. Separate dynamic class
and dynamic member cases reject, reflector-only query passes; self-rehashed member
substitution/omission, stale composition pointer and cached role mismatch reject.
These cache variants are structural joins with prototype receipts, **not cold or
cached native boots**. Prototype bridge grammar does not prove current product
entry guards. Full scanner companion/schema, static callable grammar, real compiled
role projection, production preflight audit join and all replacement/instance/
deferred registration semantics still require the exact held implementation.

Final result, source-member audit, finite recipe inventory, inputs, command/exits,
helper configurations/cleanup and hashes live only under
`artifacts/A2/contextual-di-admission-correction/**`. The first two bounded
iterations used old helper d109365c; final iterations pin actual helper
`50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431` after root's
separate accepted integration. No helper change was authored here. Before each
create/up, effective exact config was validated: one pinned image, read-only
checkout/root, network none, no ports/DB, /tmp tmpfs, only owned task output/helper
invocation writable. All owned cleanup exits0 and exact project ps reports no IDs.
Historical author30, independent30, original nine files/results/input hashes and
independent MAJOR report are byte-preserved and were not rerun. No native boot,
common source/schema write, owner rewrite, global Docker query, DB, network,
commit or push occurred. The complete correction is ready for **fresh independent
recheck**, with source grants zero. ND-H1–H4, LA1/LA2, B5, framework preconnection,
all15 source states/trees,112 boots and A2 remain open separately.
