# A2 initial native build controls review

**REPAIR_REQUIRED_BEFORE_NATIVE_COMPILE** for the four frozen sources. This is an initial controls review of an unfinished implementation; acquisition evidence is verified below. Native output, startup/source authority, owner boots and A2 are not accepted. The reviewer ran no Docker, network, DB, PHP or native build.

The reviewer confirmed cwd and Git root `/home/vostrikov/projects/edufy`, read AGENTS, ACTIVE, current status/handoff/contracts, the exact source-free build lease, prompt00ac, accepted detail/correction/whitelist and root readback. `frozen-code.json`, rather than stale `initial-code.json`, was authoritative. All four sources and all224 checkpoint-index evidence hashes were verified before and after the checks.

| Frozen source | SHA-256 |
| --- | --- |
| docker/php/Dockerfile.cli-authority | `86c4c557e493ea31c82bede9f49c47c110f56a500471f7d6f6c3e95bc422a78b` |
| scripts/hybrid/build-native-authority.py | `7bd5bcea6b198f62af79dd41354b27e2b80ec82cd2d05cb397b5f49b1ca6afb3` |
| scripts/hybrid/native-build-record.schema.json | `1158617124df0db68c4ae4266579833cbd84e090358d0f1df8b9c8a5dc69bb08` |
| scripts/hybrid/test-native-build-record.py | `bf1f901ef289f7687b2bc38599155bd503a96463230403257273efe0505039b9` |

## Concrete precompile defects

**NB-IC1 — native entry gate trusts an incomplete caller lock.** At helper lines475–478, `offline-experiment` checks only `inrelease_sha256`, then calls `build('offline-experiment', 'cli-candidate', 'none')`. Four independent fixtures reached this call: a one-property unsigned lock, empty packages, changed first-package SHA256, and changed OCI config. A sentinel replaced the build function and raised immediately; this proves the routing defect only, without executing or accepting a build. Evidence: `lock-gate-sentinel.json` and retained `review.py`.

Before any compile-capable invocation, rederive/validate the complete signed acquisition evidence, exact package set/type/name/version/architecture/filename/size/hash, verified OCI/rootfs/base identity and consumed acquisition/cache identity. Compare the retained lock against that derivation, rejecting missing/extra/changed fields and bytes. A pinned Release string or caller acceptance flag cannot substitute for this gate. Use distinct command labels/immutable evidence on revalidation so the existing successful acquisition and failed rootfs diagnosis remain preserved. Native RUN network=none is necessary but does not repair the gate.

**NB-IC2 — verified helper copy differs from consumed helper path.** `preparer()` hashes `REVIEWED/build-extensions.sh`, but the imported preparer's `expected_files()` reads `native-startup-authority-detail-correction/build-extensions.sh` without a digest. Current originals match the accepted helper pin, yet the frozen builder does not enforce that equality. In a copy-only fixture, redirecting the imported preparer's input directory to reviewer-owned copies and appending an inert comment produced a different helper hash; `context(prepare=True)` still returned `source_free=true`. All original proof files remained untouched. Evidence: `payload-pin-check.py/json`.

Validate the actual returned `inputs/build-extensions.sh` bytes against `PINS['build-extensions.sh']`, or consume the exact verified copy. Keep that check on every immediate prebuild context validation. The accepted preparation path already validates upstream archives and16 INIs; its recipe is explicitly replaced by the leased new recipe. Preserve the accepted helper's11 module retention/configuration behavior.

## Verified controls and acquisition evidence

The exact context has24 files and16 INIs; the inherited whitelist retains exact-file descendant denials. Six existing pure test groups passed after relocating only artifact/scratch/environment constants to the reviewer lane. Three additional independent rejects passed: parent traversal, dangling parent symlink and FIFO read. The accepted preparer/recipe/helper pins284583/96d3/5d86 are intact. The new recipe retains acquisition requests, offline install/compile, inherited sodium plus11 compiled modules, original16 INIs and GD/Redis feature scope. No archive enumeration, retention suite, whitelist matcher or owner boot suite was replayed.

The helper uses the exact leased builder name, isolated Docker/buildx/HOME/temp paths, explicit builder on inspect/build, no `--use`, immutable resolved official BuildKit manifest/config with amd64 checks, exact container/image identities, one `/var/lib/buildkit` volume, and no exposed ports. Retained builder records bind image `moby/buildkit@sha256:3eea2ed5d1766c44eb4740853abf56ba85ad40b2c8d4a22e047cbacf15f463c8` and config `7aa9c01694e3204e29894f401b1a6e65b4d117471dff40a1e240a6bb53d6a0e2`. This is record/source inspection; the reviewer did not query Docker. Continue to verify the exact builder identity and owned state when resuming.

Independent host `gpgv` exited0 against the retained keyring/InRelease. The complete uncompressed Packages bytes match the signed Release SHA256/size; all60 retained deb filenames match the lock set, signed name/version/architecture/filename/SHA256 and actual size/hash. Lock hash is `034dae6dd5ec974072853b955c4b9da665520836110ae24b6eb22c7becc5760d`. Acquisition build/gpgv/60 dpkg-deb command evidence exits0 remain intact. This verifies the signed lock bytes; inherited base trust still needs the implemented check below.

## Exact required next work

The frozen rootfs verifier genuinely rejects only extra `provenance.json`; it has no missing/differing image files. Independent readback confirmed all9192 local statement subjects exactly equal projected regular image paths/hashes, all OCI blobs validate, and all18 computed uncompressed layer diff_ids equal current config. Local and OCI predicates differ only at `/runDetails/metadata/buildkit_metadata/layers/step8:0`. OCI statement subjects are empty; the verified attestation descriptor's `vnd.docker.reference.digest` binds the actual image manifest645765e5. These are diagnostics, not an implemented exemption.

Implement an exact exporter attestation binding: validate the one regular local provenance file, statement type/predicate type, duplicate-free exact subject/path/hash set, hash-verified OCI wrapper/attestation blobs/reference digest and predicate correspondence. Explicitly derive and constrain the observed step8:0 metadata difference; reject all other changes. Exclude only this validated exporter file from image inventory; retain its own hash/evidence. No blanket filename/metadata ignore is acceptable. Compute uncompressed diff_ids in the helper and require exact count/order/config equality before using the official base diff-id prefix to establish inherited keyring trust. Fetch/hash-bind the pinned official base manifest/config under the author's authorized acquisition scope, then verify unchanged inherited/current/retained keyring. The frozen `verify_base` was not executed in the author's failed chain and currently trusts declared diff_ids without recomputing them.

After NB-IC1/NB-IC2 and these acquisition binding checks are repaired, run the real offline cache experiment. If acquisition cache cannot be reused, retain the actual failure and implement only a justified immutable acquisition OCI frontend. Actual compile/export, all11 archive/source/generated/config/output joins, recursive ELF/distro/config closure,12 shared modules/16 INIs/GD+Redis features/73-package extension compatibility, genuine record/schema negative checks, fresh owned repeat byte comparison and final independent implementation review remain required final tasks. The current permissive nested schema and absence of final joins/repeat are unfinished work, not fake final acceptance or reasons to replay unrelated suites.

## Commands, failures and cleanup

Literal reviewer commands:

```text
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-initial-controls-review/review.py                 # exit0
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-initial-controls-review/oci-readback.py           # initial exit1, corrected exit0
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-build-initial-controls-review/payload-pin-check.py     # exit0, reproduces NB-IC2
```

The initial reviewer OCI diagnostic assumed an in-statement image subject, found the actual empty subject list, and failed exit1. `oci-readback-initial-failure.json` preserves it; the corrected check explicitly records empty subjects and validates the descriptor reference. This correction does not alter the author failure or grant authority. `signed-lock-readback.json` records the exact nested gpgv argv/environment/stdout/stderr hashes/exit. Existing six-group output is in `scoped-suite.log`.

Both unique ignored reviewer scratch paths `storage/hybrid/native-build-initial-controls-review-82d96f` and `storage/hybrid/native-build-initial-payload-pin-97d0fa` were removed and checked absent/non-symlink. Reviewer resource creation: zero containers, volumes, images, builders, networks, DB or PHP processes. The author's exact retained resources were neither queried nor cleaned. Only this report and `artifacts/A2/native-build-initial-controls-review/**` were written; no source, original proof, authority, aggregate, global state, SKILL, Swiss, Insiders, .env or other project writes occurred. No commit/push occurred. Terminal/evidence hashes accompany this report.
