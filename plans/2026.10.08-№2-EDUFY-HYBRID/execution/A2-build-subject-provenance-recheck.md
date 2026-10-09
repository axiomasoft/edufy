# A2 build-subject provenance — independent held-v2 recheck

2026-10-09. Reviewer `cheap_build_subject_provenance_recheck`, separate from the
correction author. **MAJOR BS-R1: the held production target helper lacks the
required pre-start validation. Do not apply v2 yet.** The corrected role and
Composer provenance behavior passes the independently checked historical witness.
This finding concerns the common helper that must enforce its own execution
controls, rather than the test wrapper which currently supplies those controls.

CWD and Git root were independently verified as
`/home/vostrikov/projects/edufy`. Read AGENTS, ACTIVE, actual status/current
checkpoint, handoff, original native implementation review and PL-H1 evidence,
correction report, exact patch, terminal receipt, actual scripts and receipts.
Only this report, `artifacts/A2/build-subject-provenance-recheck/**`, and ignored
`storage/hybrid/build-subject-provenance-recheck/**` were written. No SKILL,
Swiss/Insiders/other project, .env, DB, networked application, global Docker
inventory, common/product source write, patch application, commit or push.

The exact held v2 patch SHA256 is
`36412ba02e9fe7a635744d3f91a86e79913652ea93f2fc4959f9841aa60c12e9`.
Unchanged common artifacts.py is
`d109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1`.
An independently implemented unified-diff reader reconstructed it entirely in
memory; compiled module bytes match
`e8ee0a0db5a75e4dc505f17c441e607157408a437207f0ff720f7edda98e4e07`.
The author's patch generator and test harness were read but never executed.

All 231 author-indexed evidence hashes match actual files. Terminal/report/index/
probe linkage matches. Readback independently confirms 37 final provenance/mount
cases, six no-target API cases and all 34 final genuine tooling invocations.
Their actual created-container receipts have disabled healthcheck, network none,
no published port bindings, correct rendered/actual mounts, exit0 and exact
cleanup. Earlier failed attempts and original PL-H1 RED evidence are preserved.
Those 34 calls were not rerun wholesale.

## Independently checked behavior

Own command:

`python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/build-subject-provenance-recheck/run-recheck.py`

Shell and script exit0; 22 finite cases, 12 genuine target Composer operations.
The own wrapper validates the exact created container before any execution:
pinned image, PHP entrypoint, created state, read-only rootfs, disabled healthcheck,
network none, empty published ports, no DB/credential environment, exact rendered/
actual bind mounts and writable binds exclusively inside reviewer scratch.
Each exact owned container ID is absent after cleanup. No global listing or
cleanup was used. Candidate copy and every exact replay directory were removed;
receipt directories remain as evidence. Own stdout/stderr and detailed literal
argv/exits, rendered configurations and before/after actual container inspections
are retained under the recheck artifacts.

Fresh authentic historical candidate succeeds with roles `["http","console"]`.
Fresh current-subject reuse performs plan/finalize/inspect again and returns the
same immutable data. The original widened-role counterexample rejects before a
target invocation. Duplicate, removed, reordered and wrong-type roles also reject.
The original `ReviewForgedClass => bootstrap/runtime.php` self-rehashed classmap
counterexample rejects after fresh plan/finalize and before inspect. A separate
side-effect payload in vendor/autoload.php similarly rejects; its effect file is
absent. Self-rehashed package-edge and projected-root mutations reject after the
real plan. Copied subjects and caller acceptance flags reject. Ordinary verify
continues to reject schema0. Source closure calls remain zero.

Independent AST comparison confirms prepare, promote, source_coverage_api,
build_projection, selected_composition, invoke_projection, target_projection and
unpack_package are unchanged. The original verify closure/edge/return tail is
preserved exactly, with only the integrity factoring. The factory compares the
full raw generated path/hash set before inspecting only its fresh tree. Reading
the actual Composer implementation confirms committed root/lock, package roots,
satisfiers, classmap, runtime, revision and deterministic suffix drive the plan;
the genuine finalize disables scripts/plugins/repositories/network and retains
validate, zero-operation dry-run install and platform checks. Closure, locked
records/package trees, projected root/lock, edges and toolchain are compared with
these independently regenerated results rather than just candidate digests.

Own adversarial readonly-input cases reject ambient root, duplicate, overlap,
missing path and symlink before target tooling. Author evidence additionally binds
source/package/InstalledVersions/PSR/autoload metadata mutation and stale epoch
rejections. Private MappingProxy identity/epoch and complete current replay are
preserved. The substantive provenance correction addresses both original PL-H1
counterexamples.

## MAJOR BS-R1 — controls are enforced only by a test wrapper

In the exact held patch, target_php renders Compose configuration, checks network,
rootfs, ports, service set, source paths and a set of readonly sources, then calls
`compose up` directly. It never creates and inspects the actual container before
execution. It does not check the rendered image, entrypoint, environment,
healthcheck or exact source-to-target relationship of every overlay. Its readonly
check compares source membership alone, so a declared input mounted over the
projection executable passes. Finally, production cleanup checks `compose down`
exit but does not verify absence of the exact owned container. Both the author's
and this review's stronger checks intercept subprocess.run in harness code;
they are absent from the held production implementation.

Five independently written, **no-execution** subprocess fixtures fed the production
helper these rendered mutations while preserving its checked fields:

- substitute an unadmitted image;
- substitute the PHP entrypoint with a shell;
- add credential/DB environment;
- redirect the requested RO artisan overlay over
  `/app/scripts/hybrid/composer-projection.php`;
- reenable an executable healthcheck.

All five passed the production rendered validation and reached `compose up`.
The fixture raises at that point, so no unsafe image, shell, credentials,
database connection, overwritten executable or healthcheck was actually run.
Literal attempted argv and `actual_execution=false` are in review-receipt.json.
This is a demonstrated validation gap, not a claim that one of these unsafe
configurations was executed in Docker during the review.

The factory authenticates committed composer-projection.php bytes, but not the
current docker/compose.hybrid-tooling.yaml bytes. Its stamped target_image value
therefore cannot replace actual pre-start image/configuration validation. With
the current unchanged Compose file, the genuine probes ran safely; that finite
observation does not put the required checks into the production helper.

## Exact next lease and required checks

No common implementation lease is granted for v2. A bounded author correction
may change only the held target_php/helper patch and owned correction evidence:
enforce exact rendered source/target/type/read_only mounts, pinned image/PHP
entrypoint, intended environment and disabled healthcheck; create the exact owned
container, inspect and validate its actual image/configuration/security/mounts
before starting it; verify cleanup against that exact ID. Authenticate the fixed
Compose recipe or equivalently require its complete expected rendered contract.
Keep no .env, network none, no ports, bounded own writable paths, RO immutable
inputs, normal argument defaults and the existing factory/provenance/verify flow.
Failure paths must also remove only their owned container/project and replay tree.

A fresh independent recheck must compile the resulting exact new patch in memory,
verify the five mutations now reject before execution, inspect a genuine positive
pre-start receipt and cleanup, and rerun only the affected original role/classmap,
current replay and control-flow regressions. Once that passes, a root integrator
can receive a source lease restricted to scripts/hybrid/artifacts.py with exact
old/new hashes. Post-application scoped checks must cover ordinary schema0
rejection/candidate verification and the accepted verify closure/edge and promotion
failure paths, plus authentic/current subjects and both original PL-H1 forgeries.
Do not repeat all 34 author calls or unchanged native/owner suites.

Historical input revision remains
`b8ad741f41cf9b648ca96dab173e642fa45d553b`; historical immutable source remains
`8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8`. No current Academy tree compatibility,
LA-1 catalog integration, native LA-2 authority, contextual source acceptance,
owner boot, 15 source closure acceptance or A2 completion is granted. Original
PL-H1 RED remains historical evidence; BS-R1 keeps the new common lease held.
