# A2 — closed contextual DI admission detail

2026-10-09. **DETAIL_READY_FOR_INDEPENDENT_REVIEW; common and owner source HELD.**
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
Closure callers cannot mint that permission. This uses existing binding records/
source-index provenance, not a new unrestricted factory allowlist. Source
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
composition test location selected by integrator). Source-proof schema changes
are required only if indexed descriptors cannot represent exact spans; they need
an explicit separate lease, not implicit permission here. Selected owner fragments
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
