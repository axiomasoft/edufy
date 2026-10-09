# A2 root integration — independent bounded implementation review

2026-10-09. Scope: root's canonical contract relocation/deduplication, artifact
DI metadata derivation and common provenance join, source binding integration,
bootstrap builder entry, and composition observation command/HTTP diagnostic.
Module owner adaptations were not re-audited. Root is the implementation and
correction author; this reviewer writes only this report and
`artifacts/A2/resume-root-integration-review/`, with one protected task scratch at
`storage/hybrid/a2-resume-root-integration-review` for the existing-stage clone.
No Swiss Knife Man instructions, Insiders, `.env`, product/generated autoload,
application boot, database/services, commit or push were used.

**Result:** one concrete root build blocker was found, corrected by root and
independently rechecked against actual staged PHP and serialized metadata.
The requested implementation groups have bounded acceptance. Current physical
stage/source admission, runtime registrations and the15/56/112 integration gates
remain pending; this review does not accept a stage or mark A2 complete.

## Finding and correction

The replacement `derive_di_metadata` cached only `di` and `php_files` from the
fresh structural analysis. `derive_role_policy` calls `validate_audit`, which
joins DI member IDs to the ordinary `analysis['sites']` relation. An actual
structural scan of the copied community preparation stage passed initial recipe
validation, then failed with **KeyError: 'sites'** before any role policy/sidecar
could be produced. This blocked both preparation and the common replay path.
The initial failure is retained in `serialized-metadata-initial-failure.json`.

Root corrected the cache assignment to preserve the full freshly issued
analysis. Corrected helper hash:
`df1176e5ebf7a79d4e2ef806dba6e9db085a9f0147865c5d22e6e3a3ad6c86f6`.
The independent corrected run starts with an empty process cache, uses the same
existing task clone and real structural AST compiler, and reaches the standalone
integrity inspection boundary successfully. It then proves these serialized
negatives, with cloned inventory/composition/process receipt hashes deliberately
updated to match the tampered bytes:

- Audit raw-byte whitespace replacement is rejected as
  `Actual AST-derived DI metadata differs`.
- HTTP's policy digest replaced by console's digest is rejected by the same
  freshly derived metadata comparison.
- Stale raw recipe bytes are rejected as `Committed DI recipes differ`.

These checks stop before metadata inspection/generated PHP execution; they do
not assert source admission or runtime acceptance. Actual evidence is
`serialized-metadata-results.json`; exact isolation and original-stage hashes
are in `serialized-probe-preflight.json`. The original6461-file stage is unchanged.

## Canonical headers and owner records

The current contract manifest has43 exact exports:23 existing relocated exports
and20 added by root. All20 new canonical files equal their original source bytes
and declared hashes. They are13 interfaces, six readonly DTOs with empty promoted
scalar/contract constructors, and one scalar enum; no foreign model/provider or
business implementation was copied. Each owner is a canonical consumer, and all
listed signature dependencies are exported to every consuming profile. Existing
unusual ownership mappings were preserved rather than inferred from namespaces.

All23 historical original paths are absent already; the deduplication handles
that established relocation. When an original is present it must equal the
canonical bytes, then its owner inventory path is removed before adding the
canonical contract source. A bounded, isolated pure helper fixture exercised the
actual `refresh_manifest` over15 profile inventories: selected canonical headers
remain and original duplicate paths disappear; unequal original bytes reject.
No Composer or PHP product load was used. This supports the physical source-list
transformation, not final classmap acceptance.

Static readback checked all257 current `source.*` records, including aliases.
Each has the actual source hash and process roles covered by its true selected
active/pending provider; ApplicationBuilder is the explicit builder origin.
Existing592 fragment records retain disposition, capability, provider, process,
abstract/concrete/lifetime and dependency values; none was removed or promoted
from pending capability to active. The exact18 recipes and two existing named
replacements remain. Counts are read from the actual snapshot, not treated as
registration/runtime acceptance. `static-integration-readback.json` retains the
per-record evidence; actual fresh registration equality is still pending.

## Artifact metadata and common provenance

The initial `di_inputs` draft was superseded before acceptance: a full audit
hashes Composer-generated PHP whose revision/suffix changes with a new commit,
so committing that raw hash creates a cycle. Its synthetic helper diagnostics
are retained as superseded material, not final mechanism or stage evidence.

The reviewed replacement copies exact committed recipes, generates fresh
Composer PHP, removes temporary build/tooling directories, and only then derives
the audit and every selected process policy from the immutable actual PHP and
selected records. Audit, recipes and complete process admission values enter
the materialized inventory and process hashes. The cache key includes actual PHP
hashes, structural tool hashes, committed recipe bytes and records; the corrected
cache retains the ordinary site relation required by validation.

The only new omission in `build_projection` is process `di_admission` within
composition; source, role, provider, record, capability and recipe semantics
remain in their committed projections. Existing source proof/status omissions
were not broadened. Derived admission is authenticated separately: standalone
integrity recomputes and compares the full composition and raw sidecar whenever
recipes are present; accepted artifacts require them. A legacy schema0 candidate
without these files remains a quarantine integrity subject, not launch authority.

The common `verified_build_subject` first joins committed source/package/recipe
bytes and committed projected composition, then independently rebuilds Composer
output. It compares freshly generated raw metadata before inspection, derives
the full admission from that fresh PHP, and compares the complete derived
composition plus raw audit before trusting the candidate sidecar. Final immutable
inventories/receipt checks remain. This common replay path was source-reviewed;
the bounded checks here exercised the standalone serialized admission boundary,
not a new complete Composer/source/launch replay or current physical stage3.

## Bootstrap and observations

Root bootstrap now constructs the builder once and enters configuration through
`RuntimeApplication::initializeBuilder`. The static configuration closure captures
the exact selected app, and kernel registration remains inside that witnessed
builder phase. The runtime writer implementation is a dependency reviewed in
its own lane; this root review does not re-certify that API independently.

`VerifyCompositionCommand` and the HTTP diagnostic share
`CompositionObservation::collect`. They obtain actual command names, schedule and
selected migration registry, then snapshot actual registrations. No command,
scheduled operation, migration or owner business method is executed by the
collector. `HealthController` enables this branch only for process environment
`EDUFY_A2_TRACE=1`, validates the actual RuntimeApplication and exact
RuntimeSelection identity, and preserves the ordinary health response with
`business_ready:false`. Both observation outputs retain that readiness value.

The execution map records the distinct actual primary paths: HTTP uses native
PHP `public/index.php` with fixed GET `/up` globals; other roles use the declared
Artisan observation command. CLI SAPI HTTP does not claim FPM/network-service
acceptance. These are source and declared launch-map observations; actual
cold/cached results and complete trace equality still belong to root's matrix.

## Evidence boundary

`reviewed-final-input-hashes.json` and `reviewed-final-root-diff.patch` preserve
the reviewed corrected source identity. Pure draft/structural fixture checks in
this artifact directory are explicitly marked synthetic or superseded and are
excluded from actual acceptance claims. The reported metadata failure/correction
and serialized negatives use actual stage source and the real AST compiler.
No failed attempt, metadata fixture, collector source read or historical
quarantine was relabeled as an accepted owner stage, artifact or process boot.

The demonstrated blocker is corrected. Final common freeze, current audit and
source gates, actual provider/registry traces, foreign-code/classmap/package/cache
negatives, sealed artifacts and56 cold/cached process pairs remain integration
work. No additional implementation defect is demonstrated in this narrow scope.
