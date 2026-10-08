# A2 — exact common registry provenance detail

Date: 2026-10-08. Author: cheap_registry_provenance; corrected detail by
cheap_registry_detail_fix. **Detail only; implementation not started. Prior
independent review found two MAJORs. This revision requires independent detail
re-review and root exact shared-path grant before implementation. Witness/parser
and controlled-loading proposals below are dependencies, not existing APIs.**

## Observed checkpoint and scope

Working root and Git root both /home/vostrikov/projects/edufy; HEAD at inspection
cf9f99867c2b81fe2bac60c9e0cea69dffff14b0. ACTIVE/status/handoff/latest second
checkpoint and third-batch map read. A1 accepted, A2 in progress, all15 source
statuses pending. School declaration/source-callback/SmallProfiles worktree edits
belong to other authors and remain untouched. No Swiss Knife Man instructions,
Insiders, other projects, global Docker inventory, database or network used.

LocalRetentionReaderRegistry currently validates reader class/subtype, stores a
Closure unchecked, invokes it in resolve(), and snapshots only factory path/line.
The actual common trace class is App\Runtime\CompositionTrace in
app/Runtime/CompositionTrace.php; no RuntimeCompositionTrace.php exists.
TenantSqlOwnerExemptionRegistry already has a sorted class-list snapshot() that
does not invoke any exemption method. CompositionTrace omits this registry.

## Exact production ownership requested

1. packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php
2. packages/kernel/src/KernelServiceProvider.php — only retention admission
   closure and its constructor wiring; existing shared allowsClass and other
   registrars stay unchanged.
3. app/Runtime/CompositionTrace.php — specialized exemption snapshot and its
   narrowly scoped nonexecuting evidence only.

No TenantSqlOwnerExemptionRegistry API change. No module/provider source,
bootstrap, Composer, composition/compiler/schema/root manifest change in this
lane. This document grants no production paths; the next handoff finishes the
checkpoint and submits the revised detail to independent review. Kernel source pins necessarily become stale after accepted implementation:
root owns their later immutable refresh. No new Kernel class/file requiring an
unreviewed manifest entry.

Narrow verification ownership: scripts/hybrid/test-registry-provenance.php
(new), its fixtures in storage/hybrid/registry-provenance/ only, and the existing
retention-reader constructor calls in scripts/hybrid/test-kernel.php.
Execution/report/review receipts belong under execution/A2-registry-provenance-*
and artifacts/A2/registry-provenance/. Other test sections remain untouched.

## Existing registration and source authority

The exact actual owner registration is FilesServiceProvider::boot():
id files.retention.attachment-holds; readerClass
Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader; factory is the
provider-bound fn () => $this->app->make(AttachmentRetentionHoldReader::class).

Its fragment record is files.retention.reader.attachment-holds, kind lifecycle,
target files.retention.attachment-holds, provider Files\FilesServiceProvider,
source Modules/Files/src/FilesServiceProvider.php, processes
http/worker/scheduler/console (architecture/composition/files.json:533–556).
It has neither reader nor class nor callbacks. **It cannot authenticate the
readerClass by itself.** CompositionManifest::recordFor() matches only
kind/target/provider (:26–34); enabled() adds membership/process/disposition
(:37–41), never reader identity.

Actual schema prohibits a narrow class addition: lifecycle has
additionalProperties=false and only model/callbacks beyond common fields
(scripts/hybrid/composition.schema.json:1594–1742;
scripts/hybrid/composition.py:16–24). Do not add reader/class, reinterpret model,
or fabricate fixture-only fields. No schema or Files fragment edit is proposed.

Proposed equivalent authority, pending independent re-review: exact source-backed
registration witness extracted nonexecutingly from the already authenticated
provider file. Its complete call must be the actual
$this->app->make(RetentionReaderRegistrar::class)->register(
    id: 'files.retention.attachment-holds',
    readerClass: AttachmentRetentionHoldReader::class,
    factory: fn () => $this->app->make(AttachmentRetentionHoldReader::class),
);
in FilesServiceProvider::boot() (Modules/Files/src/FilesServiceProvider.php:69–75).
Namespace and ordinary class-use declarations resolve both class names to exact
FQNs; imported aliases cannot be treated as plain strings or inferred from id.
The witness's literal id must equal record.target and registration id; its exact
resolved readerClass must equal registration readerClass; receiver registrar must
be Edufy\Kernel\Lifecycle\RetentionReaderRegistrar; enclosing provider class
must equal record.provider and trusted registration scope. Require precisely one
matching call, three unique named arguments, no unpacking/dynamic id/class,
and a complete supported factory expression. A different selected valid subtype
under this id, or a different enabled lifecycle target, is rejected.

The witness must also bind the supplied factory to this same call: canonical
ReflectionFunction filename equals verified provider source; getStartLine() and
getEndLine() equal the factory expression's token/AST span, which lies inside
that exact register call. Line identity alone cannot disambiguate two expressions
on one line: reject any competing factory span sharing the reflection line range.
Persist call/factory byte spans and start/end lines internally with provider full
hash and exact id/class. Do not match via regex, nearby class-name text, a comment,
string, another method/call or arbitrary enabled lifecycle record. A foreign
factory substituted under a genuine id/class must fail before any loading.
Reflection cannot distinguish a deliberately identical closure rebound at the
same span; source/binding/capture checks below remain required and immutable
loaded-opcode limits remain explicit.

Concrete candidate mechanism inside the retention-only Kernel closure:
token_get_all(verifiedProviderBytes, TOKEN_PARSE), a nonexecuting PHP builtin;
retain token byte offsets and line ranges; resolve namespace plus ordinary class
imports; parse balanced full receiver/call/argument/factory expression nodes
against the exact supported grammar above, enclosed in the selected provider
class/method. Fully consume the candidate call's tokens. Unsupported imports,
dynamic syntax, duplicate arguments, malformed expressions, ambiguous spans or
unsupported factory provenance fail closed. **No such runtime witness API exists
now.** Existing scripts/hybrid/source-scan.php:5–16,321,345–347 uses offline
nikic/php-parser and NameResolver; it is neither a production API nor a generated
runtime witness. Do not import its dev parser/autoloader into production or invent
a new artifact field. Independent re-review must settle and test the complete
bounded token grammar/source authority before granting implementation. If that
cannot be proven inside the three owned production files, record the dependency
and return a revised detail; do not broaden scope or claim implementation-ready.

Technical Kernel factory sources remain eligible only with equally exact
source-backed linkage from the registering call to that factory expression.
The observed Files witness is inline owner source. A variable/technical helper
factory needs a separately accepted complete witness grammar, never a generic
Kernel-prefix exemption. Until that dependency is reviewed, such unsupported
forms fail closed and technical positive acceptance remains pending.

The actual Files SQL exemption record is files.tenant.sql-exemption, existing
kind lifecycle, target Files\Infrastructure\Tenancy\FilesTenantSqlExemption,
same provider/source/processes (files.json:559–581). ContingentServiceProvider
registers Contingent\Infrastructure\Tenancy\ContingentTenantSqlExemption
(:104); current school fragment has no exact class-target lifecycle record.
Its actual class and source-backed registration remain visible with record=null;
trace does not certify complete fragment equality.

## Factory admission API and ordering

Keep public RetentionReaderRegistrar::register(id, readerClass, Closure factory)
unchanged. Extend LocalRetentionReaderRegistry constructor to
(Closure allowsClass, ?Closure admitFactory = null). Null admission fails closed
on registration; retaining a default makes the failure an explicit LogicException
instead of an accidental constructor ArgumentCountError for old direct callers.

Injected admission signature:
(string id, string readerClass, Closure factory, ?array admitted = null): array.
The trusted Kernel closure derives RuntimeSelection, CompositionManifest and
RegistrationScope from the existing application; callers cannot supply receipt,
root, provider or hash. register() passes null; resolve() passes the cached
descriptor. This second mode never requires a boot scope still to be active:
it revalidates the cached registration provider/record and the immutable source
authority instead. Requiring current scope at resolution would break the actual
Files factory after boot.

Order in register(): reject blank/duplicate id; require admission; verify exact
record/provider/process, provider source/classmap authority, exact source witness
id/class/factory span and closure source/binding/captures **without autoload**;
then load the authenticated reader only through the controlled route below;
then perform the existing allowsClass and subtype policy while that route remains
exclusive. Store declaration/metadata atomically only after all checks succeed.
Do not call allowsClass, is_subclass_of, class_exists with autoload=true,
ReflectionClass(string), container make(readerClass) or any executable class lookup
before provenance admission. A selected namespace is not loading authority.

resolve(): reject unknown id; revalidate cached registration/provider/process,
provider/witness/classmap/reader/factory/binding/capture sources and full hashes
before any executable lookup; compare immutable admitted metadata; perform the
existing class/subtype guard under the same proven route; then invoke factory
once and retain returned-reader identity check. Current boot scope may be null;
cached provider evidence replaces current scope only for revalidation.
RegistrationScope::run():18–19 unwinds in finally, and RuntimeApplication:67–72
wraps actual boot. Never require a live scope after boot. Rejection leaves
factory/constructor/container-resolution/foreign-autoload counters zero.
snapshot() reads retained metadata; it never recomputes changed bytes into a new
descriptor, invokes admission or runs a factory.

## SourceRoot, full hash and nonautoload class authority

Existing APIs, not assumptions: RuntimeSelection has public receipt and
ownsModule/composition/process (:9–28), no class lookup/map/loader accessor.
fromReceipt() reruns preflight (:11–20). bootstrap/runtime.php:139–144 verifies
full hashes for artifact.files before providers and :55–69 rejects path aliases
and symlink components. No global Composer loader object is a trusted receipt.

SourceRoot is the canonical real selection receipt base_path, with exact path
containment and no symlink/parent aliases. Every admitted source must be an exact
artifact.files key whose lowercase 64-character SHA-256 equals current hash_file.
Record source.sha256 must equal both artifact.files[source.path] and fresh bytes.
Provider and reader class declaration paths come from the verified classmap below;
record source.path must equal the selected provider's actual declaration path,
not merely any Files file. Require selected process provider and owning module,
current enabled lifecycle record, exact source witness linkage and provider scope
on registration. Keep existing Chatom/community policy only when the exact
source-owned authority supports it; a namespace exception alone is insufficient.

Concrete authority protocol (proposed within existing paths, no receipt API):
1. Verify artifact.files['vendor/composer/autoload_classmap.php'] and its canonical
   on-disk full hash before requiring that exact generated metadata file in a
   static unbound closure. It returns Composer's map, not user objects; validate
   array<string,string>, canonical every path beneath SourceRoot, require every
   target to have exact inventory/full current hash. Do not require vendor/autoload.php,
   call findFile(), inspect spl callback objects or consult a foreign loader.
   artifacts.py:429–433 builds exact owner/technical/contract classmap;
   :529–550 verifies generated metadata and every target against inventory.
   composer-projection.php:156–175 reads/maps it; :211–215 creates authoritative
   unambiguous classmap. getClassMap() exists in Composer ClassLoader.php:151–154,
   but a mutable caller loader map is not authoritative; findFile():442–458 may
   fallback. Require verified metadata bytes, not either mutable API.
2. Exact map[providerClass] and map[readerClass] must exist. Provider path must
   equal record.source.path under Modules/<selected owner>/; reader must be in
   the same selected owner module, have a full pinned hash, and match witness FQN.
   Reject forged selected-namespace foreign mappings, absent/stale entries and
   class aliases. If already loaded, class_exists(class,false) followed by
   ReflectionClass is permitted only after map/source authority; declaration file
   and getName() must exactly match the canonical map path and class name.
3. For an initially unloaded reader, use a bounded exclusive loader window:
   save ordered spl_autoload_functions(), unregister without invoking them,
   install a task closure whose only source is the immutable verified classmap,
   and require_once the authenticated reader file directly in an unbound static
   include closure. Transitive interfaces/parents/traits use that loader: exact
   map target and full hash first, approved selected owner or selected contract/
   Kernel/AppRuntime/locked vendor source only; no PSR/include_path fallback.
   Throw on any unknown/foreign request rather than falling through. Already-loaded
   transitive declarations must also pass map/declaration/hash checks; internal
   classes are allowed without a file. New loads never instantiate classes.
4. Keep this exclusive route through allowsClass/subtype checks; first demand
   exact class_exists(readerClass,false) and verified reflection after inclusion.
   Preserve shared allowsClass behavior for all unrelated registrars. Restore
   exact original autoload callback identities/order in finally, on success and
   every exception; remove the task loader and reject unexpected window loader
   additions. No executable source may run until all factory/source witness
   checks pass. Prove restoration in isolated subprocess tests; this is a local
   synchronous declaration-loading window, not a bootstrap redesign or general
   runtime sandbox. Implementation needs independent review of recursive loaded
   dependency checks and reentrancy/restoration before this protocol is accepted.

ReflectionFunction factory filename must be canonical and pinned. Allowed source
is selected registering owner or exact listed Kernel source, with exact witness
linkage above, never directory prefix alone. Internal/eval/missing-file fail closed.
Do not use metadata execution as a shortcut past id/class/witness rejection:
classmap PHP is trusted generated metadata, authenticated before require and
executed only after nonautoload record/factory preliminary checks. Immutable
source premises limit historical loaded-opcode claims as stated below.

Binding checks run BEFORE invocation: getClosureScopeClass() and
getClosureThis(). A scope class or bound object class must be selected owner
source or exact listed technical Kernel source and have matching artifact hash.
No namespace-only allowance; reject foreign rebinding even if closure filename
is an owner file. A null scope/binding is valid for static owner/technical closures.
The real FilesServiceProvider-bound closure is valid. A bound framework container
is valid only when object identity is exactly the application supplied by Kernel,
never for arbitrary foreign/container objects. This identity exception also covers
scope only when the scope is the actual application's already-loaded class or a
verified already-loaded ancestor; require exact classmap/source/full hash for
AppRuntime or locked vendor ancestry. A scope rebound to an unrelated foreign
class remains invalid even with the exact application as this. The actual Files
provider is an admitted owner object and scope, not this identity exception.

Inspect getStaticVariables() without invoking values: scalar/null captures are
permitted; arrays are recursively checked; captured objects must satisfy the
same owner/technical declaration policy (exact application identity exception).
Captured Closures recursively receive the source/binding checks. Reject resources
and cyclic/depth-exceeded capture structures conservatively. Do not traverse
object properties, serialize, call methods, invoke __debugInfo or query owner data.
A mutable by-reference capture is rechecked at resolve, so replacing it with a
foreign object after registration fails before the factory body. This is a
source/binding boundary, not an arbitrary object-graph sandbox.

Cached factory descriptor has exact fields:
path (relative to SourceRoot), line (positive reflection start line), sha256
(full admitted hash), source_scope (owner or kernel), scope_class (string/null),
bound_class (string/null), provider, record (existing record id).
Internal cached authority also retains exact reader path/hash, provider source
path/hash, classmap metadata hash, process, record id and complete witness
call/factory spans; caller input cannot replace it. These are runtime cache data,
not new composition/receipt schema fields. Revalidation compares this authority
and factory descriptor; by-reference capture contents are rechecked separately.
Snapshot retains current top-level class and execution_resolved=false, with
factory equal to this cached descriptor. Scope/capture contents and application
objects are never exposed. Cached descriptor remains stable after file mutation;
resolve rejects stale source instead of refreshing accepted metadata.

Hash checks prove admitted/current bytes in the immutable artifact, not recovery
of PHP opcodes from a historical overwritten-and-restored file. RuntimeSelection
preflight already hashes all artifact files before providers; readonly target
execution preserves that premise. PHP reflection cannot reconstruct loaded
opcodes. This lane must neither claim that stronger loaded-file proof nor redesign
bootstrap. An independent reviewer should flag any requirement for a stronger
loading protocol as a separate root decision.

## Actual specialized SQL trace contract

Use existing TenantSqlOwnerExemptionRegistry::snapshot() exactly once if already
resolved. Add registries.tenant_sql_owner_exemptions = that exact sorted class
list. If unresolved, add the same key with null; never omit it or silently treat
absence as an empty successfully traced registry. No resolving an uninstantiated
registry, constructing exemptions, executing SQL/exemption methods or PDO.

Add narrow trace evidence registry_evidence.tenant_sql_owner_exemptions:
resolved boolean, entries list. Each resolved entry has class, owner (actual
module name), provider (actual registering FQN), process (selection.process()),
path/sha256 (exact declaration source/full verified hash), source_scope
(owner/kernel), registration_source {path,sha256} (actual verified provider
source), record (exact existing matching lifecycle id or null), and
disposition/capability from that valid record (null when record absent).
These are trace evidence keys only, never new composition/schema fields.

Class names come only from actual sorted snapshot, called exactly once.
Use verified classmap/source authority before class_exists(class,false) and
reflection; require already loaded exact declaration, never autoload. Establish
actual owner from canonical selected Modules/<module>/ declaration, not namespace
alone. Establish actual provider/source by a unique nonexecuting source witness
in selected providers: complete
$this->app->make(TenantSqlOwnerExemptions::class)->register(exemption: new ExactClass)
call, resolved import/FQN, enclosing exact provider class and full source hash.
Snapshot does not store providers; do not label an arbitrary manifest provider as
observed. This exact-witness extension uses the same pending bounded token-parser
review dependency; if missing/ambiguous, fail closed instead of inventing evidence.
Files source witness is FilesServiceProvider:77; Contingent source witness is
ContingentServiceProvider:104. Neither constructs exemptions during trace.

For non-null record require unique lifecycle class-target match, same observed
selected provider/module, enabled current process, provider source equality and
full hash match. Absent matching record yields null with all actual entry fields
preserved. Existing matching but inactive/foreign-provider/wrong-source/ambiguous
record is a fail-closed error, never valid provenance or quietly null/omitted.
Files entry therefore names owner Files/provider Files\FilesServiceProvider /
process actual role / Files provider source / record files.tenant.sql-exemption.
Actual school entry names owner Contingent/provider Contingent\ContingentServiceProvider /
process actual role / Contingent provider source / record=null. Keep this gap and
all15 source statuses pending; no complete runtime/fragment equality claim.
Reject foreign/stale forged entries without foreign autoload/reflection. Never
call exemption bypass methods, constructors, owner readers, container resolution
of an unresolved registry or PDO.

This is an explicit bounded extension to the current untyped runtime trace object,
not a new composition kind/schema or source-gate proof. Review must approve these
exact keys. Existing SQL snapshot API and return type stay unchanged. Unresolved
evidence has resolved=false, entries=[] and registry value null; these differ
from resolved=true with a genuinely empty snapshot.

## Meaningful verification and artifacts

Use host PHP for fast narrow checks, then scripts/hybrid/artifacts.py::target_php
with a task-owned storage/hybrid/registry-provenance/ output directory. Existing
helper pins image sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad
(PHP8.5.8), validates read-only source/root, network none, no ports and bounded
writable output, and runs task-specific compose down. No global Docker inventory.
No database, PDO, .env, development Compose, network or composer mutation.

Fixtures build a limited selected-file map and actual record evidence; forged
selection cases deliberately bypass preflight only to challenge this boundary.
Negative tests must assert the expected rejection reason, unchanged snapshot and
zero factory/reader-constructor/dependency-resolution/foreign-autoload effects.
They cannot pass merely because a later missing class or return-type error occurs.

Required challenges:
1. Legitimate selected owner static factory registers lazily, metadata hash equals
   artifact.files[path], snapshot causes zero effects, explicit resolution invokes
   exactly once and returns the expected reader.
2. Legitimate owner static/null-binding and Files owner-bound factory retain
   exact source/hash. Technical positive remains pending until exact complete
   helper witness grammar is accepted; unsupported helpers fail closed.
3. Foreign source closure with selected reader; owner-path prefix sibling; missing
   artifact source key; full stale hash; eval/internal source; missing/wrong/inactive
   record or provider; wrong provider scope; foreign bound/scope class.
4. Captured foreign object/Closure (including nested array), and initially scalar
   by-reference capture changed to foreign object before resolve.
5. After registration, mutate a copied task-owned factory source or replace its
   receipt hash: stable cached snapshot; resolve refuses before body. No mutation
   of real source or broad runtime receipt.
6. Another valid selected retention subtype under genuine Files id; genuine
   reader under a different enabled lifecycle target; forged same-line factory;
   comments/string lookalikes; missing/inactive/wrong-provider/wrong-source record;
   all reject at provenance admission before executable lookup. Add unloaded
   selected-namespace foreign autoloader sentinel and nested dependency sentinel;
   assert zero calls and exact autoload stack restoration on success and failure.
   Alias/stale map/missing reader inventory fail before loading. Duplicate/wrong
   reader subtype/wrong factory result existing behavior remains after admission.
7. Actual FilesServiceProvider registration/boot in isolated fixture using real
   LocalRetentionReaderRegistry and actual Files factory, exact existing fragment,
   verified Files + Kernel + Contracts + AppRuntime/projected vendor classmap only,
   exact real record without fixture class/reader fields and exact real source
   witness. Prove initially unloaded reader is loaded by verified route, no reader
   constructor on register/snapshot, current scope null after boot and later
   factory resolve succeeds (or records the real explicit capability failure). Test all four real process
   roles with no foreign source autoload. Keep pending owner-capability failure
   explicit when factory resolution encounters it; never call skipReason().
8. Actual FilesTenantSqlExemption and ContingentTenantSqlExemption snapshots are
   traced with exact owner/provider/registration_source/process/class/path/full
   hash, Files exact valid record and actual Contingent null record, without bypass method
   call. Also test a sentinel exemption whose every method throws, plus stale and
   forged foreign entries with zero foreign autoload/reflection.
9. Trace unresolved SQL registry yields explicit null/false; resolved empty yields
   []/true; missing lifecycle record is null record evidence, not hidden GREEN.
10. Scoped legacy test-kernel and real Files probe regression on target. This lane
    can invoke existing probes but does not own their module files.

Retain exact commands/argv, exits, stdout/stderr, PHP version/image digest,
fixture/source/tool hashes, effect counters and compose cleanup receipts in
artifacts/A2/registry-provenance/. Save separate implementation report after review.
This bounded common fix does not close whole-source status, 15 final artifacts,
112 real boots, complete runtime/fragment equality or A2/program acceptance.


## Revised-detail dependencies and handoff

Independent re-review must accept the complete token witness grammar, exact
factory span linkage, verified metadata protocol, transitive class authority and
exclusive loader restoration before implementation. Current files expose none
of the proposed witness/controlled-loading APIs. If either mechanism needs a new
parser package, new manifest/receipt field, compiler/schema change or extra
production path, stop that dependency and return detail only to root. No generic
record or namespace fallback is allowed. The old detail-review remains MAJOR
historical evidence; do not overwrite or claim its corrections accepted.

Copyable next task: execution/cheap-models/00c-registry-provenance.md. This task
ends at revised checkpoint/handoff, without production edits, tests, pin refresh,
commit, whole-A2 acceptance or another implementation batch.
