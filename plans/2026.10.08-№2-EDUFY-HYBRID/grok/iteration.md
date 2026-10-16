# C4.2 — U7b Content selection

base: d0249731b32a3fe157484c85cc9705ae62654a31; implementation: c3d97903ef4dc3eebdc80bf79580fcc58ffb9e5b; status: in_progress (item).
paths: apps/content/bootstrap/catalog/capabilities.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/content/ContentStudio/CONTEXT.md, modules/content/ContentStudio/tests/Feature/Library/LibrarySegmentSelectionTest.php, plans/2026.10.08-№2-EDUFY-HYBRID/grok/units.md
ledger: New owner case actual1passed/5assertions from storage/hybrid/local/l7992b292b5/ContentStudio.json. Existing pending MediaLadder retained until consumer migration; no pending rows forwarded.

Native Content selection1 preserves producer ordering on owner records; AI media-control migration follows. Pending43 unchanged.

local: capabilities path content ResolveLibrarySegment::resolveForTopic --enable scoped existing owner read ->exit0; workspace manifest --write and strict fresh preflight ->exit0. php tools/bin/test content LibrarySegmentSelectionTest: native ContentStudio1passed/5assertions/0skipped/23deferred, runner_exit0; Library declared skeleton no-tests, exit3/1deferred, not business PASS.
checks:
- `tools/vendor/bin/pint modules/content/ContentStudio/tests/Feature/Library/LibrarySegmentSelectionTest.php`: exit0, 0.13s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.2s.
- `bash tools/bin/gate --only=content --suites`: exit0, 19.59s.
service-suites content: 9 suites, passed 6, no-tests 0, skeleton 3 (neither counted as passed), failed 0
content/ContentStudio/unit: tests=1, passed=1, failed=0, errors=0, skipped=0, deferred=1
content/ContentStudio/application: tests=9, passed=9, failed=0, errors=0, skipped=0, deferred=23
content/ContentStudio/integration: tests=9, passed=9, failed=0, errors=0, skipped=0, deferred=23
failures: none
not_run: Content publication, wire, real providers and paid acceptance remain C4.3. Real sandbox/SocKit absent per owner; /workspace and mirror CI billing remain external blockers; no closing full gate.
rollback: revert this unit; keep durable pending work and compatible decoders.
