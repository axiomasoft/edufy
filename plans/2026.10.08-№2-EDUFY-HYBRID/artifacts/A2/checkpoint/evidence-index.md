# A2 checkpoint evidence index

Each JSON file below is a byte-for-byte copy of the `origin` recorded in
`origin-manifest.json`; that manifest records SHA-256 and byte count.

- `projection-target-2-checks.json`: projection checks for target 2.
- `checker-proof.json`: checker proof receipt.
- `kernel-probe-final-receipt.json`: final kernel probe (PHP 8.5.8, 134 assertions; runtime matrix not run).
- `kernel-probe-final-failed-first-probe.json`: retained failed first probe.
- `source-coverage-target-scan.json`: target scan output (42 PHP files, 635 sites, 0 parse errors, classifications pending). This is a scan result, not accepted owner coverage.
- `bootstrap-concurrent-cache-*-identity.json`: the two surviving identity receipts from the bootstrap concurrency fixture. Their synthetic fixture identity values and unsealed state are preserved as emitted.

## Check boundaries

The bootstrap report records four fixtures (preflight 149 assertions, framework 51, cache bundle, concurrency), target PHP lint of 53 files, and no database load. These are fixture/tooling checks. They do not establish the 15 owner artifact set, the 56 cold plus 56 cached boots, or the 112-boot runtime matrix. The source coverage report records 11 scanner fixture checks on host and target; its target scan of `packages/kernel` is pending classification, not accepted owner coverage. No whole-A2 or owner closure is claimed.

## Root repeat and integration checks

`integration-checks.json` contains seven freshly executed root checks and source hashes.
`bootstrap-target-repeat-receipt.json` contains a fresh root target Compose run,
resolved resource preflight, stdout/stderr, source hashes and successful cleanup.
All four fixtures passed: 149 preflight, 51 framework, five sealed cache files,
four concurrent writers / 200 write+verify iterations. Resources: pinned PHP
8.5.8, project read-only, network none, one task output bind, no database.
These newly generated receipts are not copies listed in origin-manifest.json.

## Initially missing retained output

The aggregate stdout/log and run-level receipt for `tests/Architecture/Runtime/Bootstrap/run.php` were initially not present in the addressed `storage/hybrid/a2-bootstrap-tooling` output tree. The two copied identity receipts are outputs from its concurrency fixture, not substitutes for that run-level receipt. Root repeated bootstrap and preserved the run-level receipt above. No source-coverage verifier acceptance receipt is present; only the target scanner output was retained.
