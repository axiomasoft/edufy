# A2 — independent contextual DI detail review

2026-10-09. **MAJOR CDA-R1 / CDA-R2; source lease HELD; zero source paths granted.**
Reviewed corrected detail SHA `fc4f41d210323baa1db86521ed3a06eac3dfabf1dbc3505d9d68bd9eb1576aed`
by a separate reviewer. Edufy cwd and Git root both verified. This review owns only
this report, `artifacts/A2/contextual-di-admission-detail-review/**`, and ignored
`storage/hybrid/contextual-di-admission-detail-review/**`; the unchanged existing
helper creates its exact invocation configuration/logs. No product implementation,
owner source, manifest, helper, vendor, environment, DB, network, native boot,
other project, skill, global Docker, commit or push was changed or invoked.

## CDA-R1 — release rejection needs an actual acceptance consumer

The corrected attribute ordering is sound: Laravel Util calls
`ReflectionParameter::getAttributes(ContextualAttribute::class, IS_INSTANCEOF)`
before its virtual `resolveFromAttribute` call. Guarded build/call must inspect
indexed exact attribute identities first. Direct static BoundMethod bypasses
that entry guard and must be unavailable through a release gate, as the detail
now correctly says. The independent case `main22` proves attribute autoload1
before virtual rejection, attribute constructor0. The same unknown attribute
through independent build/call prechecks has autoload0. This is a bounded actual
framework counterexample, not a runtime interception promise.

The grantable implementation envelope is incomplete at that exact source gate.
The detail lists `scripts/hybrid/source-scan.php`, but no acceptance consumer.
Current scanner lines194–195 emit `static_access` with only the resolved class.
An independent offline fixture using an imported BoundMethod alias gives the
same class-only field shape for `::call` and `::getCallReflector`: neither has a
method identity/call span in its site record. The fixture is parsed, never executed.
Current `source-coverage.py::verify_coverage` lines470–505 can accept these sites
as ordinary closed classmap references. `verify_staged_gate` lines215–249 runs
that consumer for each actual process role; it contains no contextual/static DI
rejection. Adding scanner metadata alone either leaves the prohibition unenforced
or changes a closed result shape without specifying its consumer/schema contract.

Required bounded correction: name a finite source-admission result/API carrying
exact source hash, call span, enclosing symbol, resolved static class and method,
registration literal ID, and exact parameter/class attribute identities. Specify
how aliases and dynamic/unresolved forms are rejected rather than marked safe.
Define a technical verifier invoked by `verify_staged_gate`/`verify_coverage`
**before** source acceptance for each process, and add those exact files/tests to
the prospective envelope. Define the schema change or explicit separate held
schema dependency for persisted audit data; current `_analysis` and
`verify_coverage` accept exact fixed key sets. Test ordinary same-runtime/package
classmap attribution cannot override this DI rejection, including a self-rehashed
coverage claim. Framework BoundMethod inside the guarded Container call must stay
supported through an exact known call-site relation, not a vendor namespace grant.

The existing cache identity already includes runtime/process/revision and the
selected process composition hash (`CacheIdentity::identityFields`,
`bootstrap/runtime.php:133`). Record descriptor fields inside composition are
therefore hash-covered. The correction should say exactly how the freshly
verified DI audit/index is joined to that compiled/projected composition hash,
and checked across cold and cached selected roles before PHP use. A flag saying
“source-index verified” or a cached role claim is insufficient. This requires no
blanket native/global DI audit; LA1/LA2 authority remains separately held.

## CDA-R2 — registered Closure permit has no concrete existing authority

The detail correctly refuses to reject every Closure build and requires an exact
per-invocation permit for existing admitted bindings. It then relies on “existing
binding records/source-index provenance” without defining that provenance ledger
or its concrete API. Both `architecture/composition/framework.json` and
`kernel.json` currently contain **zero** binding records. Actual RuntimeApplication
successfully resolves `events` from EventServiceProvider's Closure at
`vendor/laravel/framework/src/Illuminate/Events/EventServiceProvider.php:17`.
RuntimeApplication also installs its own PackageManifest/router factories.
`CompositionTrace::target` currently records ReflectionFunction file/line only;
it is observational trace, not immutable source/provider/role/Closure authority.

A literal application of “existing binding records” would deny legitimate base
provider resolution; trusting all closures with a known provider/file would admit
unattributed substitutions. The author explicitly labels its prototype's blanket
Closure rejection as unsuitable for product, so it does not fill this gap.

Required bounded correction: specify the exact technical registration ledger/API
for the finite existing framework/common binding recipes needed by this runtime,
with immutable source site/provider/register phase/role attribution, the original
Closure identity, canonical abstract/concrete recipe, and internally minted
string-to-class wrappers. Specify interception of the relevant inherited
bind/singleton/scoped registration APIs, existing binding replacement and direct
Closure invocation, and a resolve/build permission stack restored in finally.
No callable supplied by a direct build caller may acquire permission by a boolean,
source filename, Reflection line, or namespace match. Include a legitimate real
base-provider factory positive, direct unauthorized Closure negative, substitution
negative, recursive resolution and exception cleanup. New binding records or
source-index/schema changes need exact prospective paths, or remain an explicit
unavailable dependency. This is a finite technical ledger, not owner business
logic or permission to audit every DI usage.

## Accepted detail and independent evidence

The finite `di_context` selector, literal record-ID-only registrar, immutable
provider/source/target/parameter/role attribution, pending inert registration,
private wrapper admission on every invocation, exact whole contextual-map equality,
alias checks, explicit unsupported grammar and owner method admission are coherent
requirements. They preserve supplied named values/default/local branches and avoid
an owner-wide Kernel gate. Current RuntimeApplication remains unpatched and RED;
plain Container is explicitly outside product protection. Neither implies an
existing active business bug: a fresh bounded application declaration scan finds
none of the queried name-DI/attribute/static BoundMethod sites.

Independent own target probe has exactly30 cases:22 main,6 Academy/Government,
2 named real. It is independently authored and does not import the author's
prototype. It proves a legitimate admitted factory, per-invocation availability,
raw unknown registration/map mutations rejected before effects, whole-map rejection
including unrelated targets, named/default/helper positives, exact actual runtime
RED and the static attribute autoload counterexample. Its mutable fixture provider
and availability fields are explicitly prototype-only; it is not product
RegistrationScope/compiler/source-index authority or implementation acceptance.
The `events` observation separately proves current real base-provider registered
Closure compatibility without invoking its nested queue/transaction resolvers.

Six owner cases use exact current CreateAdHocSession `$schools` and
GovernmentEvents `$events`: real unbound null defaults, real name-factory RED,
and prototype raw registration denial. No owner methods/providers were invoked.
Two named-real cases preserve identity of an actual RuntimeApplication supplied
as the real Container contract. These facts preserve prior bounded owner acceptance;
no all-owner suite or all-DI/native audit was run. Original nine Notifications
case files/results retain their exact input hashes and original MAJOR ND-R1;
none is relabelled GREEN or silently rerun. Author30 case receipts and21 artifact
hashes were independently checked, together with28 exact source inputs.

## Future envelope, commands and cleanup

No source grant follows this MAJOR. The intended finite common implementation
remains the author's ten listed runtime/compiler/scanner/test paths, augmented only
by exact technical source-acceptance consumer/tests and explicitly required schema
or binding-ledger paths after corrected detail and separate PASS. Owner fragments,
aggregate generated pins/source indexes, helper/build authority, vendor, Composer
and owner source stay outside it. Notifications source remains held. ND-H1–H4,
LA1/LA2, B5 audience/channel gaps, preconnection framework migration, all15 source
states,112 boots and whole A2 remain separate open dependencies.

Actual commands/exits/hashes are in `artifacts/A2/contextual-di-admission-detail-review/terminal-result.json`.
Target runner exit0, PHP8.5.8,30 cases; offline source scanner fixture exit0;
independent hash/source audit exit0. The first target run had30 cases; a second
run added the necessary legitimate real events-factory observation. Its original
owned output/config/cleanup logs remain hashed separately; no result was promoted
from an unrecorded target failure. Read-only discovery commands encountered three
nonexistent guessed optional filenames; their rg exit2 is recorded, not successful
evidence. All target commands themselves completed successfully.

Before each target up, effective Compose isolation was checked: one pinned
image/service, readonly checkout/root, network none, no ports/DB, /tmp tmpfs,
only this task's scratch and exact helper invocation mounts writable. Both owned
down commands exited0; subsequent exact project-scoped ps returned no IDs. No
global Docker query or resource operation ran. Empty task scratch and bounded
ignored invocation logs are retained as evidence. No deletion was necessary.
