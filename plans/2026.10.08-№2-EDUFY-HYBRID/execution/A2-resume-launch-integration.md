# A2 accepted native launch integration — prepared for independent review

Prepared 2026-10-09. This report covers the new controller and its sourcefree native startup premise. It records **zero actual owner primary boots**. The source review and genuine accepted artifact stage must precede the actual 112 cold/cached boots. No full A2 acceptance follows from these scoped controls.

The controller uses accepted native image `sha256:e1dc131aa6045277f9f8d3a9995e9c7fba5cb0757e84c9ecbcbe90a2013e9702`, the immutable first accepted native record and independent native review. New versioned startup authority is `architecture/authority/php-cli-startup-native-v2.json`; old authorities and native evidence remain immutable. Catalog `architecture/manifests/launches.json` selects all 15 runtimes and 56 runtime/process pairs, with cold and cached variants.

## Actual startup premise

The actual sourcefree collector ran once in the exact native image, with only the collector file mounted readonly, network none, readonly rootfs, no owner artifact, no database, no product mount, and no environment file. Before starting PHP, an unstarted raw container export independently matched 211 native/dependency/loader regular-file or symlink entries and the exact 16 INI files; no primary php.ini or application source was present. The actual collector returned zero user functions/classes and zero autoloaders. Its canonical initial-state digest is `e14cfbd4adf24ad1de4979f8858c54b9b22e775a46109c8d10da7e868c32e8fa`.

Evidence is `artifacts/A2/resume-launch-integration/collector/`: `native-before-start.json`, `result.json`, `attempt2-{image,before,start,after}/`, and `owned-resource.json`. Exact retained exited collector container: `d87ea456b75ed3c03a5e520fe2aebd9f0499cbe7ddcfd258432931ce589bb373`. The first preparer failed before PHP startup because Docker omitted optional HostConfig.Tmpfs. The continuation reused the same still-created exact container and retained separate attempt2 command evidence. No earlier evidence was rewritten.

## Launch and provenance behavior

`verified_subject()` obtains the real private current-epoch subject from `artifacts.py.verified_build_subject`. Every derivation and current-launch validation uses `assert_current_build_subject`, which genuinely reconstructs the exact committed package/source projection and generated autoload/DI metadata. Runtime, selected roles, process composition, inventory, source revision, primary bytes, packages, classmap and autoload hashes come from that common subject. Serialized or stale dictionaries never grant authority.

Before any inventory read, the input wrapper rejects excluded filenames and symlinks. Product startup mounts only the exact owner artifact readonly and fresh exact identity-scoped storage readwrite; cached startup adds the authenticated sealed cache subtree readonly. AST/Composer common-provenance replay remains trusted tooling and follows the separately authorized readonly source-input transport; it does not execute a product primary from the full repository.

HTTP starts native PHP CLI directly on `/app/public/index.php`, with GET `/up`, SCRIPT_NAME `/index.php`, SERVER_PROTOCOL HTTP/1.1, JSON acceptance and fixed EDUFY_A2_TRACE=1. This is an actual HTTP-kernel request bootstrap under CLI, with no FPM/server claim. Console, worker, scheduler and realtime start `/app/artisan runtime:composition-check` under their own selected APP_RUNTIME/APP_PROCESS. The observation checks process bootstrap/composition; business queue delivery, scheduler execution and realtime behavior require separate authority.

Every actual launch freshly creates an exact owned container, inspects its literal image/executable/argv/environment/mounts and isolation settings, independently exports native and INI bytes before start, verifies pristine owner/cache inputs, starts the actual primary, then inspects terminal exit/configuration and compares owner/cache bytes. Raw stdout/stderr and lifecycle commands are retained; JSON receipts alone are not authority.

Cached preparation uses a fixed artifact-only supervisor and the exact committed `composer-runtime-hook.php`. It starts five fresh native PHP children for packages/config/routes/events/seal. It never resets startup state or substitutes product observations. Successful operations, exact selected context, sealed identity and payload are verified before the private same-epoch cache object is minted. Owned preparation and primary outputs remain under `storage/hybrid/resume-launch-integration-20261009`.

## Frozen source and scoped checks

Exact source pins, normalized implementation AST digest and retained test command/output digests are in `artifacts/A2/resume-launch-integration/source-freeze.json`. Controller source SHA256: `cead436db38db2acea68bdae0ddd9d5be0d85dee25708b1731bd0b75ea6c30db`. Normalized implementation AST SHA256: `7a5a9509fd45b7ba4c0bb31d57b75ad4c1dee96f97fa858b30e313275f7ff32e`.

`python3 -B scripts/hybrid/test-primary-launch.py` passed 14 scoped controls. They cover exact actual native/catalog premises; review hold and ambient release-field rejection; all 56 selections and explicit HTTP/Artisan mapping; wrong role/runtime/committed role-set rejection; the real common private registry's forged-subject rejection; stale/serialized objects; literal isolated mounts; inspected mount/network/rootfs/image/environment/argv/port mutations; native export bytes/type/link/INI/parent/duplicate/application mutations; excluded filename metadata; exact cache identity/seal/payload drift; and fresh native cache child structure. Synthetic metadata/tar/PHP payload fixtures are inert and never executed or mounted. These tests do not claim actual owner boot success. The pre-activation review-hold control is intended to run before release activation.

One initial scoped excluded-path control created an empty `.env` filename sentinel solely in its new task-owned fixture, then removed it immediately. It read no real environment file or dotenv content. The final control mocks filename metadata and does not create or open environment files. This limitation is disclosed rather than claiming no dotenv filename was ever created.

## Independent release activation and actual execution

Current source declares `REVIEWED_RELEASE = None`; no CLI/environment/caller receipt can activate startup. An independent root review may publish a new immutable JSON document with exactly these fields:

```json
{
  "status": "independently_accepted",
  "implementation_ast_sha256": "7a5a9509fd45b7ba4c0bb31d57b75ad4c1dee96f97fa858b30e313275f7ff32e",
  "catalog_sha256": "4a7578f79946c567db71fd2ae263d2bd5632e64fae2b8cf84f61ac29acfcdca3",
  "startup_audit_sha256": "c11a24c873cd54ef4f2f3d5119519a28a02bce614b9879fe791a35c8e65dd65c",
  "schema_sha256": "5f2cdeefeacc0f59db0199a61d4dfebed4a3f579c5d581c98028bebe876cd432",
  "scope": "native CLI selected-process bootstrap; fixed HTTP-kernel request for http; no FPM/server/business delivery authority"
}
```

After independent review, root inserts the literal `{path, sha256}` for that exact document into REVIEWED_RELEASE. The implementation parses its own source to reject ambient mutation and compares the normalized AST (only that assignment normalized to None) against the reviewed hash. New implementation changes invalidate the review. The startup premise document's launch_review_pending status describes the pre-release evidence; accepted launch execution requires the separate exact reviewed release.

Then use a genuine schema1 accepted stage, with explicit runtime/role/variant and a new owned output path:

```bash
python3 -B scripts/hybrid/primary-launch.py status
python3 -B scripts/hybrid/primary-launch.py run --artifact=storage/hybrid/a2-resume-stages/ACTUAL-ACCEPTED-STAGE --runtime=ACTUAL-RUNTIME --role=ACTUAL-ROLE --variant=cold --output=storage/hybrid/resume-launch-integration-20261009/ACTUAL-UNIQUE-COLD
python3 -B scripts/hybrid/primary-launch.py run --artifact=storage/hybrid/a2-resume-stages/ACTUAL-ACCEPTED-STAGE --runtime=ACTUAL-RUNTIME --role=ACTUAL-ROLE --variant=cached --output=storage/hybrid/resume-launch-integration-20261009/ACTUAL-UNIQUE-CACHED
```

Placeholder stage/role paths confer no authority and must be replaced with the actual accepted stage. Python integration may obtain one current private subject, call `compile_caches`, `_derive_launch`, `execute_primary`, then `validate_current_launch` in the same epoch. Exited exact task-owned container IDs are retained in each owned-resource receipt for root-coordinated cleanup; no global Docker listing/prune/default mutation is performed. Genuine final artifact DI admission must include the actual committed cache tooling caller; failure remains terminal evidence and must be repaired in the owning accepted stage rather than bypassed here.
