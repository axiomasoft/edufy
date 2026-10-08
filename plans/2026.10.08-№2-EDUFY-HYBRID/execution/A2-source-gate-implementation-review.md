# A2 source gate — independent bounded implementation review

2026-10-08. Reviewer did not author source implementation or cheap-batch detail review. `pwd` and Git root returned `/home/vostrikov/projects/edufy`; existing dirty owner/common edits were preserved. Read ACTIVE, plan №2 status/handoff/contracts, A2 Freeze 1, source-gate detail, cheap-batch detail review, Files implementation review/design recheck, current integration report and actual scoped code. No Swiss Knife Man skills/workflows or Insiders access. Writes only this report, `artifacts/A2/source-review/**`, and unavoidable isolated tooling scratch/invocation receipts created by the existing fixed helper. No implementation/status/Git edits, commit/push, DB or network execution.

## Finding

**Major — legacy artifact verification suffix contradicts shared full-source gate.** Reviewed initial `scripts/hybrid/artifacts.py:572–578` requires each classified edge's source to be in nonpackage `source_files`, and every non-inert target to be a class. The shared verifier legitimately supports locked package/generated PHP, internal functions/constants, and include paths. Exact independent source `<?php true;` with one classified internal constant passed actual fresh scan/internal-symbol/staged verification, then full `artifacts.verify()` rejected `Unclosed active_resolution dependency: true`. The only substituted component was projection inspection returning empty authoritative class metadata for a fixture with no declarations/packages; the source gate itself was real. Executing the exact unchanged suffix AST for an admitted vendor class edge rejected `Unknown source edge input`. Repro: `artifacts/A2/source-review/security-probes.py`; initial results retained in `security-results-initial.json`. This is a closed-input compatibility failure, not an acceptance bypass. Narrow repair must use the entire independently hashed staged inventory for edge source provenance and rely on shared typed classification for non-inert target resolution. It must retain exact stage/inert proof/admission validation.

**Resolved after narrow repair, independently rechecked.** Final suffix validates exact edge source membership/hash against the already verified complete staged inventory and retains stage enum/inert proof/admission checks. The redundant class-only target check was removed after the actual shared typed gate. Original real constant reproducer now passes full artifact verification; vendor suffix also passes exact inventory provenance. New `TypedPipelineTests.test_actual_artifact_pipeline_closes_internal_vendor_and_generated_sites` ran independently on host and pinned target: **1 + 1 PASS, no skips**. It uses real Composer inspection (no stub), actual scanner/internal collector and artifact verification for owner `true`/literal `strlen`, locked-vendor `false`, generated `null`; changed bytes and an extra unclassified edge reject. `typed-pipeline-recheck.log` / `.json` retain results; `security-results.json` retains final independent original probe output. No open Major remains in this bounded implementation slice.

## Verified bounded mechanisms

- Candidate and accepted prepare first persist schema 0/quarantined. Ordinary verify rejects schema 0 before boot. Both prepare and promote publish schema 1 via temporary receipt/replace only after actual shared gate returns. Failed promotion regression leaves schema 0 and byte-identical PHP; JSON evidence attachment cannot add executable PHP. Prepare's code path was inspected; a genuine accepted prepare cannot yet execute against current owner inputs.
- Build omission is limited to specified top-level composition fields, per-profile artifact fields, and source-edge proof pointers. Nested record/capability/source hashes and edge targets remain input. Source subject hashes exact PHP bytes, authoritative classmap/packages and selected `{process,records}`; it excludes final receipt/proof/bundle. Bundle lives externally after promotion and ordinary verification plus exact selected records/process/capability/source/edge/build-provenance comparisons remain mandatory. Empty accepted bundle and forged pointer hashes reject.
- Production artifact classmap comes from actual target projection inspection; target internal symbols come from fresh collector without product autoload. Coverage recomputes every staged PHP file and exact sites, then requires exact classification/edge sets; missing generated inventory, file/site/classification/edge and byte/span changes reject. Binary fixture retained SHA `5cc1ce34e146d15b21970210b99db96dbbb70d1b3a23b1be1a65921cccf1e32a`, parsed successfully, and kept both unknown sites unresolved.
- Only identity-equal trusted Python executor and fixed verifier-owned PHP entrypoint runner may prove inert admission. Arbitrary executor mutation returned pending before calling it (zero calls). Proof runner identity is compared before semantic proof validation, so proof JSON cannot select code. Pointer bytes, subject, toolchain/image, exact independently derived cases, named exception/envelope, autoload and all eight measured effect counters are pinned/checked.
- Real owning fixture provider registers original routes/command. RuntimeRouter dispatched GET and HEAD; RuntimeConsoleApplication ran the actual command. The original unsafe constructor/body/hook sentinels are present; pending registrations replace targets before construction. Foreign source physically absent, foreign class unloaded, measured autoload/effects zero. Alternate-record omission, wrong/missing cases, wrong envelope/effects and unsupported binding/middleware semantics reject. Container/event/job/FSM/alternate mechanisms stay unsupported; declaration edges cannot hide as inert.
- Pending binding typed shape, provider/config exclusion and common callable/event checks were inspected; 36 composition regressions passed. Independent exhaustive callable/AST-symbol review belongs to another reviewer and is not asserted here.

## Executed commands and receipts

Commands ran in Edufy; all target executions used existing `target_php`, pinned PHP 8.5.8/image `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`, checkout/rootfs read-only, network none, no ports/DB services, bounded writable output and owned cleanup.

```text
python3 scripts/hybrid/test-source-coverage.py
13 tests, OK, exit 0
python3 scripts/hybrid/test-source-coverage.py --php target
13 tests, OK, exit 0
python3 scripts/hybrid/test-composition.py
36 tests, OK, exit 0
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review/run-regressions.py
8 tests, 0 failures/errors/skips, exit 0
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review/security-probes.py
shared constant gate PASS; initial full artifact suffix rejects; binary preservation PASS
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/source-review/extra-mutants.py
arbitrary executor rejected, zero calls; nested real metadata preserved; exit 0
```

The framework wrapper imports the original test module and redirects only its hard-coded author evidence output to this review's `framework-mechanisms.json`; it enables the actual original framework suite. Fixed runner scratch remains under its required `storage/hybrid/source-coverage` and temporary staged fixture was cleaned up. It does not replace production handlers or gate logic.

Actual `target_php([<review>/preflight-candidate.php], <review>)`: exit 0, PHP 8.5.8, production preflight returned `Runtime/process does not match the artifact.`, autoload count 0. Literal helper Compose argv/output retained in `preflight-target.json`; configured container/cleanup receipts are under the helper's own invocation directory.

Actual immutable owner command (literal argv/output/exit in `candidate-command.json`):

```text
python3 scripts/hybrid/artifacts.py candidate --revision 55c650f9110cbc75d474bbb4c342647145142b10 --runtime learning --package-inputs storage/hybrid/source-coverage/packages/inputs-8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4.json --output <review>/candidate-head-second --php target
exit 1: Committed source digest mismatch: app/Runtime/CacheIdentity.php
```

Initial command using `--revision HEAD` rejected `Full immutable Git revision required`; it was corrected to the actual full hash above. This dependency was not bypassed. Root refresh of exact artifact source provenance and new immutable revision remain required after stable checkpoint review.

Initial and final exact reviewed implementation/helper/schema/preflight hashes are in `source-hashes-initial.json` and `source-hashes-final.json`; regression logs, framework proof subjects and concrete observation limits are in this review artifact directory. Scoped `git diff --check`, four Python in-memory syntax checks and three PHP `-l` checks passed. No bytecode/test caches were deliberately added to implementation paths.

## Review limits and verdict

**Full source closure remains RED/pending for every owner.** Actual independently rerun projection retained **5,408 PHP / 140,646 sites / 28,400 unresolved / 0 parse errors**, including **5,380 vendor PHP and 10 generated Composer PHP**. The 8 framework +13 source +36 typed checks do not accept these remaining sites or any real owner profile. There is no genuine successful promotion/repeated promotion/accepted-prepare run because full classifications and fresh immutable owner materialization do not exist yet. Bundle current-canon comparison was inspected, with empty/hash negatives rerun; a genuine accepted real bundle drift scenario remains a later dependency.

Effects are bounded fixture sentinels and container DB/HTTP/bus traps; no universal opcode/extension-I/O interception is claimed. No DB behavior, 15 final trees/112 boots, K2/B3/B4 readiness, remaining owner lanes or A2 completion is accepted.

**Final bounded verdict: PASS for preserving this source-gate mechanism checkpoint after the resolved Major.** Quarantine, acyclic provenance, exact staged source verification, actual route/console mechanisms and the repaired typed artifact pipeline passed independent scoped checks. This accepts neither real owner source closure nor A2 completion; fresh root provenance, exhaustive classified source and actual accepted owner promotion/bundle tests remain open dependencies.
