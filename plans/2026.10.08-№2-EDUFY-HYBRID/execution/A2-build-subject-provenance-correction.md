# A2 build subject — PL-H1 provenance correction, held v2

2026-10-09. Narrow correction author, separate from native implementation reviewer.
**Detail and exact unapplied common patch only; independent correction recheck is
required before any common implementation lease.** Native bounded candidate
controller PASS is preserved. LA-1/LA-2, all 15 source closures, successful boot,
owner acceptance and A2 remain pending. This API proves build provenance only.

CWD/Git root: `/home/vostrikov/projects/edufy`. Read AGENTS, ACTIVE, status/current
checkpoint, handoff, v3 source-load detail, native implementation report,
independent implementation review and its concrete PL-H1 receipts. No SKILL,
Swiss, Insiders, other project, .env, database, global Docker inventory, commit,
push, product/common source, catalog, pin, fixed collector or fixed runner edit.
Owned paths are this report, `artifacts/A2/build-subject-provenance-correction/**`
and ignored `storage/hybrid/build-subject-provenance-correction/**` only.

## Kept RED evidence and authority boundary

Original independent review remains unchanged:
`artifacts/A2/primary-launch-implementation-review/review-receipt.json`, with
its exact `REPRO held hook accepts uncommitted allowed_processes` and
`REPRO held hook accepts invented generated classmap entry after self-receipting`
cases. The original patch hash is
`025f69cf511755d3498950132c87aa29536bde23eebab8f468715834bb4fe8ad`.
Those actual acceptances are RED; the revised probes apply the same role widening
and `ReviewForgedClass => bootstrap/runtime.php` change, with the same receipt
self-rehashing technique, and require rejection. A self-consistent digest is
still only a claim. Original evidence hashes are bound in the new receipt.

The tested historical candidate input revision remains
`b8ad741f41cf9b648ca96dab173e642fa45d553b`, immutable historical source
`8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8`. The current Academy checkpoint is
`cc439f5699b9854c0f1616456e9a12060714c192` with 1962 positive paths; these
probes do not declare that newer tree compatible with the historical catalog.

## Corrected concrete API and ordering

Retain `verified_build_subject(root, *, php='target')` and
`assert_current_build_subject(subject, *, php='target')`. The factory rejects
other toolchain selectors and caller acceptance controls; it returns only a
private registered MappingProxy object containing immutable canonical bytes,
root and current module epoch. Serialized bytes, copied dictionaries and earlier
epochs cannot confer authority. It binds committed full `allowed_processes`,
source/inventory/classmap, exact projected root/lock, package closure edges,
fresh toolchain and raw Composer metadata into its data. It does not mark
schema0 accepted and never calls source coverage, directly or via verify.

The executable ordering is:

1. Read artifact JSON and inventory without executing candidate PHP. Validate
   exact schema/quarantine state, immutable full Git revision, committed source
   spec and selected composition, module ownership, contract and manifest inputs,
   committed root lock, and the exact committed Composer projection helper.
2. Derive ordered roles from the committed runtime profile. Require unique string
   roles and exact agreement with selected composition process keys. Require
   artifact `allowed_processes` to equal that list and require the process hash
   keys to equal its set. Extra, missing, duplicate and reordered receipt roles
   reject before target execution. Bind this exact list into the private subject.
3. Reconstruct the original Composer plan recipe using committed root
   composer.json/composer.lock, committed source spec `package_roots`/`satisfiers`,
   the existing exact source-file classmap selection, runtime, immutable revision
   and existing deterministic suffix:
   `sha256(canonical({runtime, revision, spec: build_projection(source,spec)}))[:32]`.
   No manual semantic map and no current root vendor metadata supply authority.
4. Run the existing genuine Composer plan with pinned target tooling. Compare
   its exact selected package set, dependency edges and projected composer.json/
   composer.lock bytes to candidate bytes. Verify each locked record hash and
   package tree against committed package pins and runtime consumer admission.
   Copy only those authenticated package bytes; rehash each copied tree.
5. Materialize fresh committed source bytes and that locked package closure in a
   unique owned throwaway tree. Mount original recipe inputs, source files,
   projected root/lock, plan and package directories read-only. Only task output
   and tooling receipt paths are writable. Generate Composer metadata with the
   existing Composer generator: isolated home/cache, disabled scripts/plugins/
   repositories/network, authoritative classmap, existing platform/validate/
   zero-operation install checks. Confirm immutable copied inputs are unchanged.
6. Compare the exact path/hash set of **all** newly generated
   vendor/autoload.php and vendor/composer/** bytes to the candidate inventory.
   This binds ClassLoader, InstalledVersions, installed PHP/JSON, classmap,
   PSR0/PSR4, autoload files/real/static and platform metadata. No generated
   candidate PHP is executed before this comparison, or afterwards in the
   factory. Forged PHP side-effect payloads therefore reject without executing.
7. Only then inspect the trusted fresh metadata with the existing semantic
   inspector. Reuse this inspection in the factored integrity checker instead
   of requiring candidate maps. Recheck all original integrity predicates and
   current complete candidate inventory/receipt bytes after replay. Register
   immutable subject bytes only after all checks. Always delete the exact owned
   replay directory in `finally`.

Current-subject reuse repeats the genuine plan/generation/raw-byte validation
against actual current bytes, then compares subject data, classmap, inventory
and roles. There is no cache shortcut and no route through source closure.
Readonly Composer inputs and their hashes remain checked before/after tooling.

The current candidate launch catalog declares only learning/console/cold and
contains no full `allowed_processes` field. It does not account for HTTP startup.
Future independently reviewed LA-1 integration must bind the catalog's explicit
whole allowed-process list exactly to these subject/profile/composition roles;
executable contexts must be an explicit subset of that list. This report leaves
that catalog/controller integration to its separate root lease and grants no
availability for the profile's other allowed role.

## Minimal held common changes and execution controls

`artifacts.py.proposed.v2.patch` applies only to scripts/hybrid/artifacts.py and
is generated/compiled in memory by the owned make-patch.py/run-probes.py.
Production artifacts.py remains untouched. It factors the existing integrity
body into `_verify_build_integrity`; ordinary verify still calls it and retains
its original closure and edge/promotion control flow. Only the new factory
supplies already trusted inspection. Prepare/promote behavior and the source
coverage gate are preserved.

Fresh Composer needs read-only source/package overlays inside its owned writable
output, which the existing target helper cannot express. The held helper adds
keyword-only `readonly_inputs=()` with unchanged ordinary argument defaults:
all overlays must be canonical regular file/directories strictly inside the
bounded owned output, without symlinks, duplicates, overlapping mount paths or
ambient roots. Rendered config must retain every requested read-only overlay
and contain only tooling. It also supplies `--env-file /dev/null` to avoid an
ambient .env read and disables the image's inherited healthcheck. Existing RO
checkout, pinned image, network none and no published ports are preserved.

The harness changes only in-memory tooling receipt routing into its exact own
scratch. Before each actual target command it creates its exact owned Compose
project, inspects the created container and checks image, PHP entrypoint, fresh
state, read-only rootfs, network none, no published port bindings, no DB
environment, disabled healthcheck, and exact rendered/actual bind mounts. Each
writable bind belongs to the own scratch. It retains before/after inspection,
rendered config, target logs, exact argv/exits and cleanup. It checks only its
owned container ID after Compose down; no Docker-wide inspection is performed.
Image EXPOSE declarations do not publish a port; actual PortBindings is empty.

## Actual validation and handoff

The final finite receipt, exact commands/exits, stable hashes and target control
receipts are in `artifacts/A2/build-subject-provenance-correction/`. The final
terminal receipt records final counts and patch/report/evidence hashes. The
harness source is reviewable and runnable; source edits are never applied to
execute the proposed code. Expected rejection cases have no native primary
launch, Laravel boot, DB or source-coverage invocation.

An initial harness assertion incorrectly treated the pinned image's EXPOSE
metadata as a published port. It rejected before tooling started; the owned
Compose cleanup ran. That attempt and the subsequent preliminary matrix are
retained. Later pre-start inspection found inherited healthcheck configuration;
the final held helper disables it. Earlier receipts are historical preliminary
results, not final acceptance. Final controls must show `Test=["NONE"]`. A post-run harness comparison also
encountered Docker normalizing OomKillDisable from false to null. Its owned
container was cleaned; the corrected check compares actual security/mount/config
fields rather than that incidental bookkeeping value. The failed attempt is
retained separately.

Scoped verification consists of 37 affected provenance/mount cases and six
additional no-target API rejection cases, ordinary
schema0 rejection/candidate verify, original closure/promote structural
preservation and mount validation. Unchanged native startup/owner/source suites
and broad composer test are not rerun. No schema1 promotion, current source
closure, accepted catalog, native hook trust or successful application boot is
claimed. A fresh independent correction reviewer must reconstruct the exact
v2 patch from unchanged common source and recheck the authenticated positive,
both original counterexamples and ordering before an integrator can apply it.
