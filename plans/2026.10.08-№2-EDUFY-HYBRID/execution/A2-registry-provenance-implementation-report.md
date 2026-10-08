# A2 registry provenance — implementation report

2026-10-09. Author `cheap_registry_impl`. **Scoped implementation and owned host /
readonly target checks complete; separate implementation review is pending.**
No source gate, final artifacts, immutable source pins, commit, all15 source state,
A2 or program completion is claimed.

The independently accepted four-path protocol is implemented in
`LocalRetentionReaderRegistry.php`, `KernelServiceProvider.php`,
`TenantSqlOwnerExemptionRegistry.php` and `CompositionTrace.php`. All other
production paths, shared allowsClass, other registrar wiring, public interfaces,
modules, compiler, Composer files and canonical manifests were preserved by this
author. Root and Government worktree changes are separate. The only existing test
edit supplies trusted admission to the retention constructor fixture in
`scripts/hybrid/test-kernel.php`. The new focused runner is
`scripts/hybrid/test-registry-provenance.php`; all other author files are inside
`artifacts/A2/registry-provenance/` or `storage/hybrid/registry-provenance/`.

## Production result

Retention rejects unknown/blank/duplicate IDs and missing admission before reader
lookup. Kernel authenticates trusted selection/process/provider and active exact
lifecycle record, provider full bytes, exact inline id/reader/factory witness and
Reflection filename/span before requiring generated classmap metadata. It then
checks the canonical inventoried generated map and full target bytes, binding/
scope/captures and loaded dependency graph. A private verified loader window
removes all existing callbacks, includes only authenticated map declarations,
checks the controlled stack, and attempts every cleanup/restoration operation.
It restores strict identities/order on success, failure, stack tampering and nested
windows; restoration diagnostics retain both cleanup and body failure messages.
Admission stores an immutable private descriptor. Snapshot returns cached factory
metadata without re-admission or invocation. Resolve revalidates source, map,
record, process, witness and current reference captures after provider scope unwind,
then invokes once and checks the returned reader identity.

The reviewed corrected bounded parser SHA
`2221c7b9f0d6213d23edead010e71ebf70d09c514210e1a3e93ad278b889735a`
was mechanically adapted into private methods/fields of the existing Kernel
provider. There is no production parser dependency, new class or file. Its whole
file lexer rejects all six unsupported alternative-syntax terminator token IDs
before witness extraction, retaining opaque strings/comments. Retained proof suites
now delegate to the actual private production parser through a test-only adapter.

SQL preserves register and sorted snapshot, adds paired optional trusted hooks,
checks duplicate before callbacks, rejects reentry, performs admission before
storage, and rolls storage back on publication failure. Kernel supplies both hooks
and requires the exact RuntimeApplication. The trace's private WeakMap pins exact
registry/application/selection identities and class-keyed immutable descriptors.
The trusted publisher checks scope and revalidates authority, builds state locally,
and commits with one WeakMap assignment; nothing fallible follows it. The SQL
snapshot takes the resolved registry's sorted class snapshot once, requires exact
class-set equality to commits and revalidates every cached descriptor. Static
source discovery never fills missing evidence. It emits unresolved `null` /
`false,[]`, resolved empty `[]` / `true,[]`, and exact committed entries. Actual
Files retains `files.tenant.sql-exemption`; actual Contingent retains null record,
disposition and capability. Snapshot invokes no exemption execution method.

Capture support in this implementation is deliberately conservative: scalar/null,
recursive arrays, exact selected-owner/Kernel objects, recursively authenticated
owner/Kernel Closures, and the exact Kernel application object. Scope for an
application-bound Closure must be its actual verified class/ancestor; an otherwise
valid owner scope with application this rejects. Other contract/vendor objects
are authenticated as declaration graph dependencies but are not admitted as
capture objects. Independent review should explicitly confirm this conservative
reading of the accepted “source-admitted objects” rule rather than infer broader
capture support. Resource, recursive object/Closure chains and arrays beyond depth32
reject; object properties/methods/serialization are never traversed.

## Exact current production barrier

| Path | SHA256 |
| --- | --- |
| `packages/kernel/src/KernelServiceProvider.php` | `81b70889b072585d8788f728b9607d93fef9552ee9f211e864032b9a4e9a4a3d` |
| `packages/kernel/src/Lifecycle/LocalRetentionReaderRegistry.php` | `d19e6bd1d25928b6c4e0829a1c808b6ddd50fb6fc1f596576c966c50b8a8e658` |
| `packages/kernel/src/Platform/Infrastructure/Tenancy/TenantSqlOwnerExemptionRegistry.php` | `c3afe97f87791fbbb19e5995bbf8fb1a10a70cf5db82cb1b504869353ef23904` |
| `app/Runtime/CompositionTrace.php` | `84741f8b591c1733ecd925ca56d1645fa8112f6e56e797dc8a24fc24338256e3` |

Root owns canonical Kernel source hashes, fragment hashes and derivative refresh.
The source barrier above is stable for independent review; any review correction
requires a new explicitly reported barrier.

## Evidence and reproduction

Owned fresh projections use existing `invoke_projection` plan/finalize/inspect on
target from the current locked package roots. Files has 6034 files/73 packages;
School has 6717/75. They copy current physical owner sources, Kernel declarations,
Runtime sources and selected exports. They use fresh Composer metadata, with no
root Composer map/autoloader fallback. Four explicitly listed inert Files fixture
files are additional test sources for captures and adversarial declaration loading.
Receipts are current worktree fixtures, not commit pins or accepted production
artifacts. Every primary probe checks the four copied production hashes against
the current worktree before executing.

Host PHP8.4.1 and digest-pinned target PHP8.5.8 both pass:

- Real Files provider registration/boot and initially unloaded real Files reader,
  separately in http/worker/scheduler/console: **112 checks per role**. Admission,
  cached snapshot, post-boot resolution, exact public SQL trace, duplicates under
  same/other/null scopes, early foreign/eval/internal factories, wrong reader,
  application binding/scope, immutable descriptor mutation, invalid records,
  by-reference foreign replacement, scalar/nested Closure/owner object captures,
  resource/recursive-array/nested-foreign captures, unknown transitive loader,
  tampered/nested loader windows, loaded aliases, actual publication rollback,
  direct false/throw hook ordering and reentry all meet retained expectations.
  SQL execution, foreign class loader, rejected factory and exemption method
  effect counters are zero. The real owner capability failure stays explicit;
  no skipReason workaround is used.
- Actual full five-School-provider boot in all four roles: **8 checks per role**,
  zero SQL/connection acquisition before/during boot, actual public committed
  Contingent evidence with null record after scope unwind. No stop-after-SQL
  provider shortcut is used.
- Scoped existing kernel regression: **148 assertions** on each PHP version.
- Actual production parser replay: **77 author expectations** plus **42 independent
  source expectations and two distinct-id Reflection expectations** on each PHP
  version. All sixteen historical false alternative-context witnesses reject.
- Existing tenancy regression: **23 assertions** on each PHP version, in-memory
  query compilation/pretend only, no actual database.
- Unchanged old Files registration-only regression with an explicit compatibility
  wrapper: **89 assertions** on each PHP version. The wrapper preloads only the
  five exact moved Files contract declarations; the original harness remains
  unedited. Its original invocation fails at FileData because that harness's
  Files-only PSR4 map does not admit the now moved contract paths. This expected
  compatibility failure and full stderr are retained separately, not hidden or
  labeled as a passing unmodified invocation. The old harness is a legacy pure
  functional probe; new boot/provenance authority comes from the fresh projections.

Primary receipts are `host-receipt.json`, `target-receipt.json`,
`host-production-parser-receipt.json`, `target-production-parser-receipt.json`,
`host-legacy-receipt.json`, `target-legacy-receipt.json` in the owned artifact folder.
They retain argv, output, current source hashes and target cleanup/override receipts.
All passing target runs have empty stderr. Existing target_php verifies before its
owned start: fixed digest image, network none, read-only checkout, no ports and
bounded owned writable mounts; owned projects are cleaned up. No .env, DB,
other project, SKILL, Insiders/Swiss or global Docker inventory was read.

From Edufy root:

```bash
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/prepare-fixtures.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-probes.py host
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-probes.py target
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-parser.py host
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-parser.py target
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-legacy.py host
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-provenance/run-legacy.py target
```

All source states remain pending. These bounded receipt fixtures do not demonstrate
complete runtime/fragment equality, final 15 trees, 56 compositions,112 cold/cached
production boots, full source closure, A2 or program acceptance. Historical
loaded-opcode reconstruction is not claimed; hashes prove current bytes, and the
read-only target preserves the immutable source premise during a run.
