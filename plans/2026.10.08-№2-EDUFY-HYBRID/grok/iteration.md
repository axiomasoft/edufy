# C4.2 — U7b root parser architecture

base: d9feee771a3f97d974d2d109977ab1583f92744f; implementation: 59fc0719429aa5316311c358a14dbda88836ad11; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Crisis/CrisisDetectionParserTest.php, tools/tests/static-arch/AiCoreBiometricBoundaryTest.php, tools/tests/static-arch/BillingAiCoreBoundaryTest.php
ledger: Three legacy root files replaced_by actual targets; parser target moved only through probe --apply3cases. Two tooling target rows moved with actual named runner counts2/1. Pending49=ai34/root8/commerce6/school1; source A1 unchanged.

Three root files execute in owning AI or workspace static audit; actual parser3, biometric2 and Billing-boundary1. Pending49 remain.

local: capabilities path ai CrisisAgent::parseDetection ->exit0, pure two-method chain, no capabilities/tables. php tools/tests/static-arch/run.php ->exit0,22rules0failed0errors; repeat after explicit empty-directory controls22/22. php tools/bin/probe C4.2 ai --only=Crisis/CrisisDetectionParserTest.php --apply ->exit0,188passed,741assertions,0skipped; actual parser3promoted.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Crisis/CrisisDetectionParserTest.php tools/tests/static-arch/AiCoreBiometricBoundaryTest.php tools/tests/static-arch/BillingAiCoreBoundaryTest.php`: exit0, 0.15s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 109.58s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=188, passed=188, failed=0, errors=0, skipped=0, deferred=34
ai/AiCore/integration: tests=188, passed=188, failed=0, errors=0, skipped=0, deferred=34
failures: none: relocated source audits and parser passed on first test runs; explicit per-directory nonempty controls added before gate.
not_run: No real providers/sandbox, live owner-chain commands or OS SIGKILL. Static source guard is not evidence of provider integration or legal acceptance. Full gate still waits for writable /workspace; mirror CI billing remains blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
