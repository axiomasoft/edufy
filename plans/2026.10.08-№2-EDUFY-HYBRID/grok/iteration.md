# C4.2 — DEBT-ai B2c-crisis-ai

base: 1b248a3b53d561c84e3046ff9dc372db44f6089a; implementation: 62504f1615eebc4985c04c871e6d548de1927962; status: in_progress (item).
paths: architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Identity/CrisisStakeholderReader.php, modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpCrisisStakeholderReader.php, modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityCrisisStakeholderReader.php, modules/ai/AiCore/tests/Feature/Run/CrisisStakeholderClientTest.php
ledger: Removed last frozen ai.identity entry; current by_operation and three api links point to C4.2. New client test row has8actual passes; pending:C4.2 remains57.

AI crisis recipient query is wired; all16 frozen AI B2 entries are retired by actual queries or explicit unused/local dispositions.

local: php tools/bin/test ai CrisisStakeholderClientTest ->exit0,8passed,13assertions,0skipped,37deferred. Existing owner double exercises fresh typed recipients, answered empty versus failure, invalid refs/roles/scope and configured/fallback binding.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Identity/CrisisStakeholderReader.php modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpCrisisStakeholderReader.php modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityCrisisStakeholderReader.php modules/ai/AiCore/tests/Feature/Run/CrisisStakeholderClientTest.php`: exit0, 0.43s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.19s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 40.92s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=153, passed=153, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=153, passed=153, failed=0, errors=0, skipped=0, deferred=37
failures: none; eight local cases passed on first run.
not_run: Live owner-chain transport, actual LLM/Commerce sandbox (absent per owner), positive platform moderation provider (absent), OS SIGKILL, closing/full and mirror ci-gate (billing blocked). Local doubles are component evidence.
rollback: revert this unit; keep durable pending work and compatible decoders.
