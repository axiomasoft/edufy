# A2 source coverage — scanner / verifier floor

2026-10-08. **Implemented floor; owner closure and inert admission PENDING.**
No owner acceptance or whole-A2 acceptance is claimed. No shared manifests,
bootstrap/kernel source, artifact builder, or Git commits changed by this lane.

## Files and API

- `scripts/hybrid/source-scan.php`: offline in-repository nikic/php-parser AST
  with NameResolver. Only PhpParser classes are autoloaded; product PHP,
  Composer/product autoload and application bootstrap are never required.
  PHP 8.5 grammar, group/import aliases, extends/implements/traits, attributes,
  types/default expressions, class constants/class strings, new/static access,
  function/constant names, includes, resolver/registration arguments and dynamic
  class/function/method/include targets have source sites. Sites retain exact
  half-open byte spans, role, resolved target and enclosing symbol.
- `scripts/hybrid/source-coverage.py`: `scan(root, php='target')` returns
  `{scanner, php_files, sites, classifications}`; classifications start empty.
  Every `.php` staged file is included, even a file with zero references.
  Scanner identity pins wrapper bytes plus the complete local parser library.
  `verify_coverage(root, coverage, edges, classmap, internal_symbols, ...)`
  reruns the scan and compares exact file/site inventories and bytes, then
  exact classifications and used edges. `internal_symbols` has separate
  `classes`, `functions`, `constants`; `classmap` must come from authoritative
  target Composer inspection. Alias resolution uses the selected process's
  `process.aliases`, then requires the exact target in classmap/internal classes.
- `tests/Architecture/Runtime/SourceCoverage/{syntax,included,dynamic}.php`
  and `scripts/hybrid/test-source-coverage.py`: standalone offline probes using
  only task-owned temporary files below `storage/hybrid/source-coverage`.

Only syntactic imports, namespace markers and pure `::class` sites may receive
the specific nonloading reason. A `::class` inside an argument needs an edge.
Inheritance, trait, attribute, type and default-expression dependencies must
remain declaration-stage. Unknown/dynamic targets and parser uncertainty fail
verification. Conservative unresolved cases include self/parent/static and
namespaced function/constant fallback; no finite dynamic-target resolver is
claimed. Strings containing a namespace separator are conservatively scanned,
which can require additional attribution for non-class strings.

## Proof boundary

`subject_fingerprint()` binds PHP source bytes, exact classmap, packages and
selected process composition before adding any proof. It does not use a final
artifact/proof hash and avoids the self-hash cycle.

`proof_schema()` is a **semantic schema floor only**, never acceptance. It checks
named seam/operation/admissions, independently supplied exact entrypoint/case
requirements, immutable runner bytes, pinned PHP 8.5.8/image, actual
CapabilityUnavailable envelope shape and zero foreign autoload/effects:
constructor, callback, serialize, unserialize, failed, DB, network, dispatch.
Required invoke/alias/nested/failure/retry/sync cases are supplied independently
of proof JSON. Tests mutate missing failure case, subject/runner bytes,
entrypoint/alias, envelope, foreign autoload and unserialize effect.

`verify_coverage()` deliberately rejects every `inert_body`, including a supplied
executor/proof object, until a reviewed actual registered-entrypoint harness
is integrated. It cannot accept a direct requireCapability probe, fake handler,
or self-declared zero-effect JSON. Foreign absence/effect fields in a schema
fixture are not represented as observed runtime evidence.

## Actual checks

- Host PHP 8.4.1: `python3 scripts/hybrid/test-source-coverage.py` — **11 PASS**.
- Pinned target PHP 8.5.8 via `artifacts.target_php`:
  `python3 scripts/hybrid/test-source-coverage.py --php target` — **11 PASS**.
  Target tooling is network-none/read-only, with only task output writable;
  each invocation uses the existing bounded helper and cleanup.
- Fixtures verify positive exact recomputation, zero-reference coverage,
  source nonexecution, group alias resolution and byte spans; reject missing
  file/site/classification/edge, changed source/scanner hash/span/alias/line,
  actual alias/source drift, added PHP, declaration hidden as inert,
  resolver-consumed class marker marked nonloading, unknown dynamic targets,
  parser error and inert fake proof.
- Separate target scan of current `packages/kernel`: **42 PHP, 635 sites,
  0 parse errors, 169 unresolved sites, PENDING classification**. This scans
  current bytes; it is neither accepted owner coverage nor a runtime boot.
- Scanner SHA-256:
  `ba6c53d0dded4295140123c0fb910c394196dbeb65a4f1ef00b7b1dd158029cb`.
  Parser library inventory digest:
  `36de048d0fff60ed53cf20d0e827e31d9fe43ed35d4a15e09b5d5271f17472e9`.

## Integration dependencies

Root must independently review this implementation and integrate the gate into
`artifacts.py::verify()` / composition's accepted-source path. These shared
files were intentionally left to the integrator. Their existing edge-only
checks do **not** yet call this floor, so existing accepted status alone is
still insufficient to establish source completeness.

Remaining: complete real owner classifications, authoritative target internal
symbol inventory and dynamic resolution, actual harness/required-case derivation
per seam, and independent 15 artifact / 112 cold-cached runtime matrix.
