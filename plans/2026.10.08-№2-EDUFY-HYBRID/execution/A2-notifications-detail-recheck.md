# A2 Notifications — fresh independent ND-D1 material recheck

2026-10-09. **MAJOR ND-R1; owner source lease remains HELD.** This reviewer is
separate from the correction author and reviews detail, not owner implementation.
Edufy cwd/Git root verified. Only this report, `artifacts/A2/notifications-detail-recheck/**`
and ignored `storage/hybrid/notifications-detail-recheck/**` are owned. Existing
`target_php` additionally owns its bounded invocation configuration and cleanup.
No product source/helper/manifests, `.env`, database, application boot, network,
other projects, skills, global Docker, commit or push were touched.

## ND-R1 — name-based contextual factories execute before admission

The corrected detail says all47 rewritten arguments are lazy/defaultable and
that direct `build` bypasses the global default hook but remains safe through
union defaults followed by method admission. The exact47 table is accurate,
but that mechanism claim is incomplete. Laravel `Util::getParameterClassName`
returns null for union types and built-in array. `Container::resolveDependencies`
therefore calls `resolvePrimitive`; its first branch resolves contextual
`'$'.$parameter->getName()` and unwraps its Closure **before checking the default**.
See current `vendor/laravel/framework/src/Illuminate/Container/Util.php:58`,
`Container.php:1262` and `Container.php:1322`. These are actual framework bytes,
not inferred behavior from missing owner implementation.

Independent `mechanism-probe.php` uses the exact proposed Notify real FQNs,
argument order/names and private promotion in a readonly class, plus the exact
proposed TransferNotifier real Container union. It adds an observation-only
method admission; it does not rewrite or invoke owner bodies. Actual target PHP8.5.8
returns three counterexamples, each factory effects1 / body admission0:

| Case | Real Laravel contextual key | Outcome |
| --- | --- | --- |
| Notify direct build | `$drivers` | Factory runs before `array $drivers = []` default |
| Notify direct build | `$accounts` | Factory runs before `AccountReader|false|null = null` default |
| Transfer direct build | `$container` | Factory runs before real Container union default |

Minimal supported Laravel mechanism:

```php
$container->when(NDRNotify::class)->needs('$drivers')->give($effectfulFactory);
$container->build(NDRNotify::class);
```

The factory deliberately throws an independent early-effect marker after
incrementing its counter. No foreign constructor/ORM/network was actually run.
Replacing this factory with foreign resolution would happen at the same
preadmission point. Actual `App\Runtime\RuntimeApplication` extends Laravel
Foundation Application, which extends Container; neither overrides build,
resolveDependencies or resolvePrimitive. The same resolution behavior is inherited
by the product container by source evidence; the executed nine cases use plain
Container, not a native RuntimeApplication startup/boot receipt. Target runtime
construction remains under ND-H3. A read-only scan of app/bootstrap/Modules/packages
found no current `->needs(` or `addContextualBinding(` declarations, so these are
real supported mechanism/prospective-context counterexamples to the promised
universal build cases, not existing active owner business behavior. The factory executes without any foreign abstract `make`,
so the planned exact22 `beforeResolving` map cannot intercept it. `build` bypasses
the owner hook as the detail itself recognizes. This is material to the required
zero-effects construction/admission guarantee, not a claim of active product I/O.

Six positive controls confirm the boundary: unbound Notify build and FQN-based
AccountReader contextual build reach body admission with effects0; guarded
Notify `makeWith` denies before either name-based factory with effects0; Transfer
`makeWith` named real Container and direct `new(container: ...)` preserve identity
and reach body admission with effects0. All nine cases have foreign autoload0.
The author118 cases bind contextual needs by real FQN, never `'$argument'`; they
remain valid narrower evidence and do not cover these supported parameter-name
contextual bindings. The original14 negative cases remain unchanged.

Required correction: explicitly cover name-based contextual resolution for
lazy unions and `drivers=[]`, and demonstrate denial before those factories or
an explicit, source-backed admitted construction/configuration restriction
that rejects this mode before effects. Merely adding more method guards, repeating
the exact default `make` hook, nullable NamedTypes or repeating FQN-contextual
cases does not repair direct-build behavior. Any common/container/source authority
needed must remain an explicit root dependency until reviewed; this review does
not invent a new common API or approve a blanket contextual-binding exemption.
Minimum targeted common detail task: specify a closed contextual-binding/DI
admission contract, immutable attribution for admitted contextual factories,
and rejection of unknown `'$parameter'` factories before registration/execution.
Prove both actual RuntimeApplication inheritance/entry behavior and the declared
plain Container boundary; preserve supplied named values and local defaults.
This is common-root work outside the exact Notifications lease and remains a
concrete source-closure dependency. Existing bounded Academy/Government replay
results do not cover these parameter-name cases and are not retroactively rerun
or invalidated by this review. A corrected bounded mechanism/detail and fresh
separate material recheck are required before the owner source lease.

## Accepted consistency facts retained

`source-audit.py` independently compares all45 current owner PHP bytes, the
exact corrected detail/terminal/artifact hashes,16 original signatures and47
actual type/name/default/order rewrites. Notify gains exact `drivers=[]`; readonly
promotion, real named collaborators and original argument names remain intact.
It joins all30 capabilities/22 defaults/24 methods,186 execution cases,
18 surfaces,48 local/alternate cases and117 preservation cases:369 **specified**
cases. Local audit operation/admission IDs are distinguished from real composition
registrations. Method source spans/first-effect expressions, required named valid
inputs and historical A1 IDs were checked; command collaborators are covered by
planned union defaults rather than treated as missing fixture inputs.

All11 scanner helper paths/hashes have admission before ModuleCatalog traversal
and line19 `is_subclass_of`/autoload. Erasure admission is outside callbacks/catches
before line21 initial preferences delete. Both broad catches explicitly require
same CapabilityUnavailable rethrow before retry/update/log/continued success.
All12 shipped migration bodies need entry guards before model/Schema/DDL; the
separate framework preconnection case stays held. The exact two factories remain
production-tree/classmap exclusions, with model references source-classified.
CHECKs, two trigger functions/triggers, category owner/floor immutability and
rollback history protections remain required.

Local CategoryRegistry definition/assertEmitter and PreferenceResolver query
behavior is preserved with legitimate first-query traps, never synthetic ORM
success. Existing allowlist false/crisis-InApp branches, seven potentialParentIds
empty branches, metadata, pure values/casts/windows/jitter/InApp, recipient
validation/canonicalization, billing initiated_by and enrollment cancellation
rules remain concrete preservation requirements. Existing unsupported club audience
remains a B5 gap. No provider, ORM, scanner, provenance helper or blanket namespace
export is proposed. contracts23/Kernel49 and the separately accepted seven Common
exports are retained; they were not reimplemented or broadly retested.

Author572 audit checks and118 target mechanism cases are consistent with recorded
bytes/results. They are not369 executed product cases, owner provider/boot proof,
source closure or B5 acceptance. Independent consistency audit passes1011 finite
checks; the independent nine-case target probe passes its assertions while proving
ND-R1. No unchanged broad suite was rerun.

## Exact prospective source envelope and held dependencies

`source-grant-envelope.json` preserves the author's exact hashed25 existing owner
PHP paths, two new owner Composition helpers and one **existing**
`architecture/composition/notifications.json` fragment (28 paths total), with its
current SHA recorded. The author envelope SHA is
`5f50e3adf0edff46740aee359c91a05c7db62231d327279a03f530c419fd4a30`.
This MAJOR review grants **zero** source paths. Only a future separate PASS lets
root issue the exact lease; no helper/kernel/bootstrap/composer/compiler/aggregate
manifest or foreign-owner edits are implied.

ND-H1 remains reviewed local consumer registration/event loader: exported
EventRegistry has all/definition/validate/subscriber, no installation API;
Platform EventRegistryReader actively class_exists handlers/is_subclass_of
foreign events. JSON/direct handle does not install a local consumer. ND-H2 is
framework migrate rejection before DatabaseManager/migrator connection, distinct
from owner bodies. ND-H3 is accepted native process-bound startup/source-index/AST
harness and fresh closed Composer owner projection; task tooling grants no product
process authority. ND-H4 remains B5 club audience/external drivers/unknown external
send outcomes. A2, all15 whole-source states and B5 remain pending.

## Commands, hashes, isolation and cleanup

Canonical subjects: detail SHA
`74d23695ec6d41d0492ac522f1d15e6ba0b4825da13c6d5f5bada2582e21fecf`;
author terminal SHA
`b4aa27bfb3aef4feaa55924c60ce5eb0c29e8649f2299642cfd72e471556b32e`.
Exact independent argv/exits and all receipts/hashes are in `terminal-result.json`.
Final source audit exit0; target run exit0/PHP8.5.8/nine cases; target stderr empty.
Effective Compose config was checked **before** up: only tooling, pinned image,
RO root and checkout, bounded task/helper invocation bind mounts, network none,
no ports/DB and `/tmp` tmpfs. Owned Compose down exit0; no global Docker commands.
Helper hash unchanged. Cleanup scratch/own tooling state remains recorded; no
persistent product resources were created.

Reviewer audit harness attempts1/2 exited1 because it initially treated original
command collaborator requirements as missing inputs (their proposed defaults
are specified) and assumed the separately counted fragment was new (it already
exists). Both assumptions were corrected; they are not author findings. Read-only
path discovery mistakes also returned missing paths/one optional-field KeyError;
none is represented as successful evidence. No target attempt failed.
