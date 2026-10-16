# C4.2 — TOOLS probe final section

base: 780ce079e6e56a6c5a07424fe1f9f708689357c8; implementation: 9d0d8561534121d6b86f53d785dd264bd963c55b; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, tools/bin/lib/probe-results.php, tools/bin/probe, tools/tests/static-arch/ProbeRunnerCountsTest.php
ledger: No promotion; pending55 unchanged. Native registry/settings draft is saved separately and absent from this commit/gate. Source ledger is byte-for-byte unchanged.

Probe final-section rewrite is balanced and semantically checked before writing; real-ledger and escaped-string regression cases pass.

local: php tools/tests/static-arch/run.php ->exit0,19rules0failed0errors (one new serializer regression). Real test-migration ledger two-section in-memory roundtrip ->exit0, full semantic equality; source/render digests in probe-serializer-real-ledger.json. No service test rerun before gate because wrapper/service behavior unchanged.
checks:
- `tools/vendor/bin/pint tools/bin/lib/probe-results.php tools/tests/static-arch/ProbeRunnerCountsTest.php`: exit0, 0.17s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 108.57s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
ai/AiCore/integration: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
failures: Registry probe exited255 before test launch: old serializer retained an extra closing bracket when touching c4_2_units (the final ledger section). json_decode rejected the scratch bytes before file_put_contents, so original ledger was preserved. Reproduced boundary in regression; fixed scanner and whole-document semantic guard. Domain draft isolated for this tooling unit.
not_run: Registry/settings draft is not executed or accepted in this tooling unit. No live sandbox; full gate/workspace and mirror billing inputs still pending.
rollback: revert this unit; keep durable pending work and compatible decoders.
