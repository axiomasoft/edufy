# A2 native primary launch — independent implementation review

2026-10-09. Reviewer `cheap_primary_launch_impl_review`, separate from author.
**Bounded candidate controller and observed startup facts PASS. Exact unapplied
common build-subject hook MAJOR; do not apply it. LA-1 production authority and
LA-2 native startup trust remain pending.** No boot PASS, contextual source
positive, owner closure or A2 completion follows from this review.

## Reviewed subject and scope

CWD and Git root are `/home/vostrikov/projects/edufy`. The first inspection was
at b8ad741; the completed review ran at root's independently accepted Academy
pin commit `cc439f5699b9854c0f1616456e9a12060714c192`. Native subject deliberately
remains historical source `8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8` and build/input
revision `b8ad741f41cf9b648ca96dab173e642fa45d553b`. This review independently
compared all 1960 unique historical positive source hashes with Git blobs at
both revisions. It makes no compatibility claim for root's new 1962-path tree.
All 15 current source states remain pending.

Read AGENTS, ACTIVE, status/current checkpoint, handoff, accepted v3 detail and
its separate review, author report/terminal/receipt, actual new controller,
schema, diagnostic collector, tests, catalog/audit, relevant existing integrity
and Composer projection code, and exact proposed patch. No source, manifest,
common helper, pin, fixed collector or fixed runner was edited. No SKILL.md,
Swiss/Insiders/other project, .env, DB, global Docker inventory, commit or push.
Existing author evidence and unchanged original scoped regressions were read;
there was no reason to rerun broad unchanged suites.

Author terminal pins, report/receipt linkage and all 12 listed tool/catalog/audit
hashes matched actual bytes. In particular `scripts/hybrid/artifacts.py` remains
`d109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1`;
controller `2283f788a5d9a2646fa3260bc676a6fd6f9c6357d63dfbeea6629b5200a424b8`;
catalog `dea74224672eb7a0069e90b7427187f96de2e436ee907576cbcae09cace8fede`;
audit `84f4d5c03dd23098f470e34dc681d09eca1ccb8f3f14f5c265d2264f9aeb117c`.
Fixed internal-symbols and entrypoint-runner remain the exact v3 pins.

## Candidate implementation and real prefix witness: bounded PASS

Private frozen subject/spec/actual objects contain immutable serialized bytes,
registered identity, seal and current module epoch. Serialized evidence, copied
objects, fake nonces and earlier epochs cannot confer authority. The catalog,
audit and schema candidate bytes are fixed by common constants. There is no
caller-selected executable, argv, environment or accepted flag. Selectors are
restricted to learning/console/cold. Pending candidate objects reject source
validation; `LAUNCH_AUTHORITY_REVISION=None`, `REVIEWED_STARTUPS=frozenset()` and
the final common-hook rejection preserve the closed production path.

The reviewer copied the untouched historical owner tree into only
`storage/hybrid/primary-launch-implementation-review/learning-cold`. Only
in-memory output/receipt routing was changed to respect this review's lease;
controller/catalog/source bytes were not changed. Existing target tooling
logic was retained with its invocation receipts redirected into this scratch.

The actual primary was `/usr/local/bin/php /app/artisan list --raw`, CWD `/app`,
exact image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
executable SHA256
`d9f11dce4b8933175c5354a80254bd04fb8b5d0878584b8d9b74eab008ab62ba`.
Docker Path/Args/effective Entrypoint, full Env, sole read-only owner mount,
read-only rootfs, network none, disabled healthcheck, no ports/capabilities,
no-new-privileges and fresh lifecycle were checked before and after execution.
No shell, `-n`, `-d`, prepend or state reset was introduced. Pre-start export
compared the actual container's 32 selected native/config/script bytes and
original parent-component types; base application paths were empty directories.

Final owned container
`e8f3b6561ce68156b8307740dc21ef507113b50366030fd7b601dff32ee96587`
exited **255**, stdout empty, with `/app/artisan(11): edufy_runtime_preflight()`
and the preserved `Runtime/process does not match the artifact.` exception.
Artifact/environment runtime learning and process console match; console is in
the artifact's allowed processes. Reading the unchanged preflight predicate
establishes that schema 0 is the sole failing term. Source inventory hashes
before/after both equal
`a50669bd4a2e3c1d618383abe60a8c720ac0236fcb7e6a23ebdff5815e891a14`.
Exact `docker rm <owned ID>` exit0 is retained. This proves the bounded prefix
witness through preflight and authentic quarantine rejection. Composer/Laravel
were not reached. It is neither successful boot nor a source availability grant.

37 raw native audit/hash-inspection evidence hashes were independently checked.
PHP 8.5.8/CLI, selected ordered INI observation, full environment observation,
extension names/Redis 6.3.0 and collector fingerprint agree with candidate values.
The collector has no product load, named declarations or reset; exact complete
bytes/types, sole included path and absent user/Composer state were verified.
The actual native CLI contract remains a proposed console deployment contract,
not an accepted account of existing FPM/NGINX startup.

## MAJOR PL-H1: the proposed common hook does not replay complete provenance

Exact held patch
`artifacts/A2/primary-launch-implementation/artifacts.py.proposed.patch`, SHA256
`025f69cf511755d3498950132c87aa29536bde23eebab8f468715834bb4fe8ad`,
was reconstructed and compiled **in memory only**, never applied/written as
source. Existing verify/closure/promotion control flow is preserved by the
factoring. The new private registry/MappingProxy bytes, foreign-object rejection,
fresh integrity replay and no source-closure recursion work on the baseline.
Committed source/input-manifest/composition/contracts/package-byte comparisons
are useful. They do not establish all claimed build provenance.

Two fresh counterexamples, with actual unchanged target inspection, reproduce:

1. Change only `artifact.json.allowed_processes` from the committed profile's
   roles to `["http","console","unreviewed"]`. `verified_build_subject` accepts.
   It reads the committed profile but never compares this receipt field with it
   or the selected composition's exact process set. Merely hashing the changed
   artifact into subject data does not reject the unreviewed role.
2. Add `'ReviewForgedClass' => $baseDir . '/bootstrap/runtime.php'` to generated
   `vendor/composer/autoload_classmap.php`, then recompute only the receipt's
   `files` and `autoload_sha256`. Committed source/input manifests, source bytes,
   package records and package trees remain unchanged. `verified_build_subject`
   still accepts; its returned map includes that invented class mapping. Returned
   classmap hash becomes
   `5d54c6df0c8ac4ab61a4c9459ff42a6fa973e918b8bc0f538a03485f9717190c`.
   Existing inspect checks that targets are inside the artifact; integrity checks
   compare their paths/hashes with the candidate receipt. No fresh Composer
   generation binds that semantic map to committed inputs.

This MAJOR applies to the proposed provenance API and prevents applying/enabling
the hook. It does not demonstrate a bypass of the present fixed candidate catalog
or the intentionally closed production acceptance path. All scratch mutations
were restored; final owner-tree inventory matches the original snapshot.

Minimum correction retains `verified_build_subject(root, *, php='target')` and
`assert_current_build_subject(subject, *, php='target')`, private registered
immutable subjects, fresh replay and no source closure. Derive allowed processes
from the exact committed runtime profile and selected composition, require both
sets to agree, and reject receipt/catalog widening. Bind them into subject data.

Replay Composer `plan` from committed root `composer.json`/`composer.lock`,
selected source spec's exact `package_roots`/`satisfiers`, exact source-derived
classmap input, runtime, immutable revision and existing deterministic suffix.
Compare exact selected package closure, edges and projected root/lock semantics
with the artifact. Generate Composer metadata afresh in an owned throwaway tree
from those immutable source/package bytes using the pinned Composer tool with
network/scripts/plugins disabled. Compare generated semantic classmap, autoload
files, PSR maps, InstalledVersions and relevant root loader/configuration with
the actual artifact. Do not execute candidate-generated PHP to establish its
own trusted provenance before this binding. Current replay must redo these checks.

Minimum correction tests reject invented/widened/missing process roles, the exact
invented classmap above, redirected autoload/PSR mapping and altered projected
package closure/root; accept the original generated artifact; reject changed
source/package bytes, stale/copied subjects and later mutations; assert no
source-gate recursion. Scoped existing verify/promotion regressions are required
when root actually integrates the corrected factoring. Do not refresh source pins
or substitute the new Academy tree for this historical witness.

## LA-2 boundary and finite next work

Candidate observations establish exact observed bytes/configuration and behavior
through this primary's preflight. They do not bind the PHP binary, built-in and
12 shared modules to an independently admitted build and its pre-main behavior.
The missing premise is concrete: exact versioned source/build provenance for this
image's interpreter/modules and known native startup/config/file-loader hooks,
including MINIT/RINIT and Redis, which permits interpreting the diagnostic state
as the initial state of this direct product invocation. Matching clean snapshots
alone cannot prove absence of prior extension-driven execution.

This is an admitted runtime trust boundary, not a demand to prove arbitrary C or
global native correctness. Obtain a known reproducible source-free runtime build
or verifiable upstream build attestation, pin its interpreter/module/config bytes
and build inputs, review that bounded pre-main loading/hook premise, then rerun
only changed-image diagnostics and native primary evidence. Unknown custom hooks
remain pending. If the image changes, recompute catalog/audit identity rather than
copying the old observation or tooling digest.

Root may integrate the candidate-only controller/schema/diagnostic catalog/audit
with pending status and empty production authority. First delegate the finite
shared-hook correction above, then use a separate independent recheck. Separately
resolve the exact runtime build/startup premise and commit/pin the external launch
authority/startup allowlist only after independent acceptance. The controller's
accepted-subject adapter/current replay remains an integration task; removing its
explicit hook rejection alone is insufficient. No common/source acceptance grant
is issued here. Contextual source implementation, process-context coverage and
HTTP/FPM are later distinct lanes.

## Commands, evidence and cleanup

`python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/primary-launch-implementation-review/run-review.py`
completed 10 grouped checks, including 10 additional effective-config mutations,
forgery/role/epoch negatives, actual native witness, immutable pins and both hook
counterexamples; final command **exit0**. The first attempt completed all behavior
checks but exited1 when saving fractional timing through canonical JSON, which
forbids floats. Its stdout/stderr and native cleanup are retained. The rerun used
integer milliseconds and produced the complete receipt; no implementation changed.

Evidence: `artifacts/A2/primary-launch-implementation-review/review-receipt.json`
SHA256 `e9736c8865c93710b09e28bb532406b011cae23112e629488e455622d33ae084`.
Exact literal Docker/Compose commands, resolved configurations, raw stdout/stderr,
native pre-start observations and cleanup are saved in that review directory's
`primary-runs/**` and `tooling/**`. Both primary containers and all 16 owned tooling
invocations cleaned up; no global discovery/cleanup was used. Common/tool hashes
at entry and finish match. Ignored scratch is retained only beneath the exact
review-owned directory. No accepted source positives or owner boots: **0 / 0**.
