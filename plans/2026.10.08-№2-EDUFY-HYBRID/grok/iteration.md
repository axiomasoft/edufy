# C4.2 — TOOLS probe actual counts

base: 784e0fe2ee1bb5654f0d25d75c28857ddb8b7ed1; implementation: da5f6570114c8064a8bf172207d3b150f77c49fa; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, tools/bin/lib/probe-results.php, tools/bin/lib/test-local.php, tools/bin/probe, tools/tests/static-arch/ProbeRunnerCountsTest.php
ledger: No test row promoted; c4_2_units records tooling proof. The two schema promotions retain correct actual counts11/15. Pending:C4.2 remains55.

Probe migrations use canonical per-file JUnit counts; missing/empty/skipped/error facts cannot move a file. Dataset proof8cases from6declarations.

local: php tools/tests/static-arch/run.php ->exit0,18rules0failed0errors (four new accounting rules). php tools/bin/test ai AgentEntitlementsClientTest ->exit0,8passed,17assertions,0skipped; canonical summary emitted under storage/hybrid/local/lbd6bbe6b0f/AiCore.json. Consumer parser checked actual8 against source6 declarations ->exit0 (probe-counts-actual.json).
checks:
- `tools/vendor/bin/pint tools/bin/lib/probe-results.php tools/bin/lib/test-local.php tools/tests/static-arch/ProbeRunnerCountsTest.php`: exit0, 0.17s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.14s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 106.38s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
ai/AiCore/integration: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
failures: No test failure in this unit. Inspection proved an accounting defect: six source declarations execute eight native cases, so the old declaration counter would under-report a promotion. Four regression rules cover actual datasets, empty/skipped/errors, missing canonical facts and malformed count types.
not_run: No new service business behavior, no owner capability enabled, no live sandbox. Closing/full and mirror green CI still await the recorded external inputs.
rollback: revert this unit; keep durable pending work and compatible decoders.
