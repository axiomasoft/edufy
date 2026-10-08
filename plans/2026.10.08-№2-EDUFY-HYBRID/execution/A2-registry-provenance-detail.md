# A2 — final bounded registry provenance detail

2026-10-09. Author: cheap_registry_final_detail. **Detail and nonproduction
parser proof only. Independent final detail review is the next gate; production
implementation has not started.** This revision settles the two MAJORs in
[A2-registry-provenance-detail-re-review.md](A2-registry-provenance-detail-re-review.md).
Both independent reviews remain historical evidence, unchanged.

Edufy cwd/Git root verified; entry HEAD `38fc28204f35deb57f3149916111edb298e954f3`.
ACTIVE/status/handoff/contracts/current fourth-batch map and actual source APIs
read. Root-owned/Government worktree changes preserved. A1 accepted, A2 in
progress; all15 source statuses remain pending. No other project, Swiss/Insiders,
DB, .env, global Docker inventory, source gate, compiler, schema or pin changes.

## Exact implementation scope after accepted independent review

1. `packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php` — retention
   admission/cache/revalidation and source metadata.
2. `packages/kernel/src/KernelServiceProvider.php` — retention-specific closure
   and wiring, plus SQL-specific admission/publication closure and binding only.
   Shared `$allowsClass` and all other registrar wiring stay unchanged.
3. `app/Runtime/CompositionTrace.php` — specialized SQL committed-descriptor store,
   publication and snapshot join; narrow private witness/source helpers can live
   here and serve the two Kernel closures. No new production class/file.
4. `packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php`
   — optional trusted constructor callbacks and private registration flow only.
   Root explicitly allowed this extension for final detail, conditional on review.

Public `RetentionReaderRegistrar::register(id, readerClass, Closure factory)` and
`TenantSqlOwnerExemptions::register(exemption)`/sorted `snapshot()` stay unchanged.
No provider/module/manifest/receipt field, bootstrap or Composer change. Later
implementation verification may own `scripts/hybrid/test-registry-provenance.php`,
its task fixtures, and only retention constructor calls in existing `test-kernel.php`.
This detail task owns only this document, final report, `artifacts/A2/registry-final-detail/`
and `storage/hybrid/registry-final-detail/`. Root refreshes pins after acceptance.

## R1 — actual committed SQL provider, never inferred from class snapshot

The class-only snapshot loses provider identity. Finding a source call cannot
prove it ran. SQL evidence therefore comes only from the trusted registration
lifecycle below; a static witness validates its descriptor but cannot create one.

Concrete constructor becomes `( ?Closure $allowsClass = null,
?Closure $admitRegistration = null, ?Closure $onRegistered = null )`. Require both
new callbacks or neither; a half-configured instance throws before registration.
Both null retain direct legacy operation, but populated legacy instances have no
committed evidence and specialized trace fails closed. Kernel always supplies both.
Admission signature is `(string $class): array`; publication signature is
`(TenantSqlOwnerExemptionRegistry $registry, array $descriptor): void`.
Only trusted Kernel closures create/receive descriptors; callers supply only the
existing exemption object. Descriptor values contain scalars/arrays, no callbacks,
application/selection/provider/exemption objects or by-reference mutable state.

Registration order is exact:

1. Obtain `$exemption::class`; reject an existing class **before any callback**.
   Reject private registration reentry before callbacks (including guard/admission).
2. Set the private in-progress flag under `try/finally`. Run existing `$allowsClass`
   policy. Null/false/throw stops with unchanged registry and trace.
3. Admission reads current trusted `RegistrationScope`, which must be non-null,
   and selection/manifest from the exact Kernel application. Verify selected
   process/provider/owner, canonical provider/classmap/exemption declaration paths
   and full hashes, and exactly one SQL source statement for this class in that
   provider's directly declared boot method. A descriptor does not come from a
   manifest provider guess. Admission itself publishes nothing.
4. Check matching class-target lifecycle records: absent gives `record=null`;
   an existing unrelated-provider/inactive/wrong-source/ambiguous matching record
   throws. A valid record must match provider/owner/process/source/full hash.
5. Store the exemption at its class key. Invoke trusted `$onRegistered` synchronously
   with the registry identity and validated immutable descriptor. On throw, unset
   the just-added exemption and rethrow. Reset in-progress in `finally`.
   After successful publication, only nonthrowing flag reset/return remain.

CompositionTrace maintains a private `WeakMap` keyed by the concrete registry
object; each value pins the exact application and RuntimeSelection object identities
and a class-keyed descriptor map. Kernel's publisher pins those identities when
wired, and never accepts app/selection identities from register callers. The
narrow publication method verifies descriptor shape/class, pinned identities,
trusted current provider and authority, and absence of an existing class entry
before mutation. It builds the entire new value locally; **one WeakMap assignment
is the commit write, with no throwable work afterward**. Invalid publication
throws before that assignment, so registry rollback cannot leave orphan evidence.
Nested registry registration is rejected; publication cannot run owner callbacks,
exemption methods, constructors, container resolution of owner readers, or DB.
A duplicate from the same/other/null scope cannot replace the first descriptor.
Process failure/OOM is outside recoverable exception atomicity; no durable trace
claim is made. In a successful synchronous registration the evidence is visible
only after all checks and object storage; no user code observes an intermediate state.

Specialized snapshot accesses only an already-resolved concrete SQL registry.
Call its sorted class `snapshot()` exactly once. Join each class to the committed
entry for that exact registry/app/selection; missing descriptor or class-set
mismatch throws. Revalidate cached provider/process/record/map/source/witness/full
hashes; scope may now be null. Do not refresh a descriptor from changed source.
A static source call must never fill missing evidence. Separate applications and
separate registry instances cannot borrow entries from each other.

Emit `registries.tenant_sql_owner_exemptions`: unresolved `null`, resolved exact
sorted class list (including `[]`). Emit `registry_evidence.tenant_sql_owner_exemptions`
with `resolved` and `entries`: unresolved `false/[]`, resolved `true/entries`.
Each committed entry contains `class`, actual module `owner`, actual `provider`,
current `process`, declaration `path/sha256`, `source_scope`, provider
`registration_source {path,sha256}`, `record`, `disposition`, `capability`.
Missing record retains null for the latter three. Files has
`files.tenant.sql-exemption`; actual Contingent has null. Neither is promoted to
complete runtime/fragment equality. Trace does not construct exemptions or call
SQL/bypass methods. Caller-side `new` already happened before register; the
admission/trace promises concern its own effects.

## R2 — complete bounded inline witness grammar

The standalone reference algorithm is
[artifacts/A2/registry-final-detail/witness-parser.php](../artifacts/A2/registry-final-detail/witness-parser.php).
It is a proof artifact, not an application runtime API or a parser dependency.
After acceptance, copy/adapt only its private mechanism into the owned existing
production paths. The supported language and failure behavior are settled here.

Lex with `token_get_all($verifiedBytes, TOKEN_PARSE)`; syntax errors reject.
Every token retains original byte start/end and line start/end. Byte intervals
are half-open `[from,to)`, including expression/statement tokens but excluding
surrounding trivia. Discard whitespace/comments/doc comments for parsing. Constant
strings are opaque; collapse an entire interpolated quoted/backtick/heredoc region,
including interpolation braces, into one opaque token. Never inspect string text
for registrations or anonymous functions. Pair only structural code `()[]{}`;
unmatched/unsupported tokens reject rather than infer a span. Before collecting any
provider, class, or registration witness, reject the presence of any code token with
ID `T_ENDIF`, `T_ENDFOR`, `T_ENDFOREACH`, `T_ENDWHILE`, `T_ENDSWITCH`, or
`T_ENDDECLARE`, using the exact failure reason `unsupported-alternative-syntax`.
This conservative whole-file gate keeps alternative-syntax control bodies outside
the bounded grammar. It checks token IDs only; strings and comments remain opaque.

The file has exactly one nonempty ordinary semicolon namespace. Support namespace
ordinary class imports **before class declarations**:
`use Name [as Alias] [, Name [as Alias] ...] ;`. Name tokens are `T_STRING`,
`T_NAME_QUALIFIED`, `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`; import targets are
ordinary non-relative class names. Alias is one `T_STRING`; aliases must be unique
case-insensitively. Reject group/function/const/late imports and braced/multiple
namespaces. Resolve leading `\\` directly; `namespace\\X` relative to the namespace;
otherwise replace an imported first name segment, or prefix the current namespace.
Preserve canonical FQN spelling and require exact equality to classmap and supplied
class. Trait-use inside a class and closure-use inside a function are not imports.
No runtime class_alias, inheritance lookup or namespace-only identity inference.

Select exactly one top-level named class with exact provider FQN, then exactly
one **directly declared** named `boot` method. Other class/method/nested function/
closure/anonymous-class/control-block bodies are skipped by paired delimiters.
A candidate is a complete statement beginning at the direct boot statement depth;
conditions, assignments/expressions, strings and comments are not witnesses.
The receiver consumes exactly `$this -> app -> make ( ClassRef :: class ) -> register (`;
resolved registrar must be `Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar`
or `Platform\\Contracts\\TenantSqlOwnerExemptions`. Unsupported receivers never
supply authority. Matching candidate bodies must fully consume `) ;` and reject
suffix calls/operators. Unsupported registrar calls can be skipped, but cannot
satisfy the requested witness.

Retention has exactly three unique named arguments, in any order, optional final
comma: `id`, `readerClass`, `factory`. Reject positional/unknown/duplicate/unpacked
arguments. Id is exactly one single/double quoted `T_CONSTANT_ENCAPSED_STRING`
whose nonempty interior comprises ASCII `A-Z a-z 0-9 . _ -`; escapes/interpolation
are rejected. `readerClass` is exactly `ClassRef :: class`. Literal id equals both
existing record target and supplied id; exact resolved reader equals supplied
reader; precisely one matching id call is required. A different enabled target
or valid selected subtype cannot supply this relation.

Factory is exactly one of these two productions, fully consumed up to its
argument comma or closing `)`:

- `fn () => $this -> app -> make ( ClassRef :: class )`, with the same reader FQN.
  No static arrow, params, return annotation, extra make argument, nested producer,
  variable/helper, wrapping expression, suffix operator or ternary is supported.
- `[static] function () [use ([&] $variable [, [&] $variable ...] [,])] [: Name] { Body }`.
  Use-list is nonempty when present, variables unique, return type one simple name
  token, no nullable/union/intersection/parenthesized type. Body is one fully
  balanced PHP block; TOKEN_PARSE validates its syntax. Hashed owner body is
  trusted source, not evaluated/interpreted by admission. No outer suffix tokens.

SQL has exactly `register(exemption: new ClassRef [()] [,]) ;`. No constructor
arguments, anonymous/dynamic class, variable exemption/receiver, duplicate/unpacked
arguments or expression suffix. This matches actual Files and Contingent statements.
Require exactly one matching class statement for the current trusted provider;
a witness in a different provider never substitutes for the actual scope.

Enumerate **every** anonymous function/arrow token in code throughout the verified
file, including nested expressions/bodies. Closure header grammar for enumeration
is `[static] function [&] (balanced parameters) [use (balanced captures)]
[: [?] Name] { balanced body }`; arrow enumeration is `[static] fn [&]
(balanced parameters) [: [?] Name] => Expression`. Expression ends at first
structural outer comma, semicolon or unmatched closing `) ] }`, skipping complete
paired delimiters; nested arrow tokens are still enumerated separately. Unsupported
anonymous headers/types or unprovable endpoint reject the file conservatively.
This enumeration can accept surrounding general expression bodies without accepting
them as the retention factory production. It does not become a general expression
parser. If any other anonymous expression shares the candidate factory's exact
start/end line pair, reject `factory-line-ambiguity`, including nested/same-line
expressions. Anonymous text in strings/comments never competes.

Bind supplied Closure's canonical ReflectionFunction filename and start/end line
pair to **this call's** factory byte span under the verified provider full hash.
Retain exact call/factory spans, resolved id/reader/provider and full source hash
in private immutable admission cache. Foreign/eval/internal/nonfile factory fails.
Line equality alone is insufficient; competing span rejection is mandatory.
Reflection cannot distinguish deliberately identical closures recreated/rebound at
one source span; source/binding/capture checks below and immutable artifact premise
still apply. Technical variable/helper factories remain unsupported and fail closed;
there is no pending implementation choice or Kernel-directory fallback in this slice.

Real proof extraction: Files call `[3882,4154)`, factory `[4079,4142)`, line74;
Files SQL `[4282,4382)`, line77; Contingent SQL `[6030,6135)`, line104. Actual Files
provider hash `23d1819cbb60f9a5d9d26704116a1ba750e1aa5d13770c1c169347278d843f1b`.
The source record lacks reader/class, and lifecycle schema disallows them. Exact
source-call linkage supplies reader authority without changing schema or fragment.

## Retention admission, authority and loading

Concrete registry constructor becomes `(Closure $allowsClass, ?Closure $admitFactory=null)`.
Null admission rejects registration explicitly. Trusted admission signature is
`(string $id, string $readerClass, Closure $factory, ?array $admitted=null): array`;
register supplies null, resolve supplies its private cache. Inputs cannot supply
root/receipt/provider/hash. Unknown/blank/duplicate id checks precede admission.
Registration requires actual non-null provider scope; resolution revalidates cached
provider/record/process/source after boot scope unwind and never requires live scope.

Before executable lookup: authenticate selection/process/provider/current lifecycle
record/source full hash, exact call id/reader/factory span and reflection source;
then authenticated generated classmap and binding/capture sources. Do not call
shared guard, autoloading class_exists/is_subclass_of, ReflectionClass(string),
container make(reader), findFile or a foreign loader before this provenance boundary.

SourceRoot is canonical receipt base_path; reject aliases/parent traversal/symlink
components and escapes. Every source is an exact artifact.files key with lowercase
64-character SHA-256 equaling fresh full bytes. Record source hash also equals that
inventory entry; provider path is its actual declaration, not any selected owner file.
Authenticate `vendor/composer/autoload_classmap.php` canonical path and full hash
**before** its sole metadata require in a static unbound include closure. This PHP
metadata remains executable trusted generated bytes; never require it to shortcut
nonexecuting preliminary record/factory/witness rejection. Validate returned
array<string,string>, canonical inventoried target paths and full current hashes.
No vendor/autoload.php, mutable Composer getClassMap/findFile or PSR/include_path
fallback. Existing artifact generation/classmap verification is the authority.

Require exact map entries for provider/reader; provider map path equals record
source, reader source belongs to selected owning module and exact witnessed FQN.
Already-loaded classes are reflected only after map/source authority, with exact
ReflectionClass getName and declaration file; aliases/foreign files fail. Validate
loaded parent/interface/trait graph recursively with visited set; internal classes
need no file. Same graph authority applies to binding/capture object declarations.

For initially unloaded reader, save ordered SPL callback values, check every
unregister result, install exactly one verified-map loader, direct require_once
reader via static unbound include. Each transitive request first authenticates
map/path/hash and approved selected owner/contract/Kernel/AppRuntime/locked vendor
source, then includes; unknown/foreign requests throw without fallback. Keep this
exclusive route through loaded dependency graph and unchanged guard/subtype checks.
No object construction during declaration loading. Check the window stack is
exactly the controlled callback after its body; unexpected additions are an error.
In finally unregister **all** current callbacks, restore saved callbacks in exact
identity/order, check every result and strict stack equality. Nested windows restore
the enclosing controlled callback, then outer restores the original stack. Store/
return metadata only after successful restoration. A restoration error rejects,
including during a body exception; retain both error causes for diagnostics.
This synchronous loader window is not a general runtime sandbox/bootstrap redesign.

Factory binding/scope must be exact hashed selected owner or listed Kernel class.
Null static binding/scope is valid. Real FilesServiceProvider binding is valid.
Exact application object identity is the sole container exception; its scope must
be its actual already-loaded class/verified ancestor, with exact inventoried
AppRuntime/locked vendor map/path/full hash. Foreign scope with application this
still rejects. Inspect getStaticVariables nonexecutingly: scalar/null, recursively
checked arrays, source-admitted objects, recursively checked Closures. Reject
resource/cycle or depth over32. Do not traverse object properties, serialize,
invoke methods/__debugInfo or query owner data. Recheck by-reference captures before
resolve so replacement with foreign object fails before body.

Cache factory descriptor fields `path,line,sha256,source_scope,scope_class,bound_class,
provider,record`; internal authority additionally pins reader/provider/map full
hashes/process and witness spans. snapshot returns cached descriptor unchanged,
`class` and `execution_resolved=false`, without admission or invocation. Resolve
revalidates immutable authority before any executable lookup, guards within proven
route, invokes factory once, checks actual returned reader identity. Byte/receipt
mutation never refreshes admitted metadata. Hashes establish current immutable
bytes, not historical overwritten/restored opcodes; readonly target preserves that
premise. No stronger opcode reconstruction claim.

## Evidence and implementation verification

[Final report](A2-registry-final-detail-report.md) links host8.4.1 and digest-pinned
readonly/network-none PHP8.5.8 receipts: **77/77 checks each, exit0, stderr empty,
zero product-autoload/owner-boot/owner-method/DB effects**, owned Compose cleanup
passed. Tests verify real statements/FQNs/spans, aliases/FQNs/relative names/import
shadows/trivia/strings/interpolation, full expression consumption, duplicate/unpack/
dynamic/wrong reader/factory/context, nested/same-line anonymous ambiguity and
reflection exact/foreign/eval/internal/wrong-span/stale-fullhash. Each negative has
an explicit retained expected rejection reason. Only an inert generated provider/
registrar fixture is executed to prove PHP reflection linkage; actual providers
are tokenized, never booted. No parser package or DB is used.

After independent detail acceptance and root exact path grant, implementation
must verify both registry and trace state for SQL duplicate same/other/null scope,
false/throw guard, throw admission, rejected publication/rollback, successful unwind,
reentry, distinct applications/registries, descriptor mutation, missing committed
evidence and Files-valid/Contingent-null/invalid-record cases. Snapshot exactly once;
throwing exemption methods stay uncalled. These are runtime checks, not claimed
by the parser proof.

Retention implementation checks must include initially unloaded real Files reader
under all four roles, exact real fragment (no invented class field), boot scope null
then resolve, source/binding/nested capture/by-reference mutation, foreign source/
eval/internal/same-line substitution, valid different subtype/id, wrong/inactive/
missing/wrong-source record, map alias/stale/missing hash and foreign/nested loader
sentinels. Assert expected early reason, zero constructors/factory/container/foreign
loader effects on admission rejection, immutable snapshots and exact loader stack
restoration on success/failure/nesting. Keep actual owner capability failure explicit;
never call skipReason to hide it. Run scoped legacy/kernel/Files regressions on target.

The next action is **separate independent final detail review of this document and
its parser proof**, then concrete implementation within these four existing paths.
Do not repeat a broad architecture audit. Neither parser proof nor review closes
all15 source statuses,15 final trees,56 compositions/112 actual boots, A2 or program.
