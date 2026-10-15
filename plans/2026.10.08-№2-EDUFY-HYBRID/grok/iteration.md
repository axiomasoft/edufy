# C4.2 — DEBT-ai B2c-member-ai

base: f76b884e1f3238b3a2b3d83d8cbb715ae5234abd; implementation: b4b019fd97a6ea0dbbdcda762513b1225192b138; status: in_progress (item).
paths: modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpSchoolMembershipReader.php, modules/ai/AiCore/tests/Feature/Run/MembershipClientTest.php, apps/ai/service.json, architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/identity/http/v1/operations.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Identity/SchoolMembershipReader.php, modules/ai/AiCore/src/Infrastructure/Unavailable/IdentitySchoolMembershipReader.php, modules/ai/AiCore/tests/Support/InteractiveWorld.php
ledger: Removed four frozen membership debt entries; narrowed nine current links and by_operation/app consumes/owner consumer metadata. New client test row:9 actual passes; pending:C4.2 remains57.

AI reads current schoolIds/inSchool via Identity; unused staff ports retired. Two B2 privacy/crisis entries remain.

local: php tools/bin/test ai MembershipClientTest -> exit0,9passed,16assertions,0skipped,37deferred. Fresh withdrawal, typed facts, unknown/absent/errors, explicit tenant and configured binding covered.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpSchoolMembershipReader.php modules/ai/AiCore/tests/Feature/Run/MembershipClientTest.php modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Identity/SchoolMembershipReader.php modules/ai/AiCore/src/Infrastructure/Unavailable/IdentitySchoolMembershipReader.php modules/ai/AiCore/tests/Support/InteractiveWorld.php`: exit0, 0.46s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-member-ai-base-contracts`: exit0, 0.11s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.13s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 89.19s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=135, passed=135, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=135, passed=135, failed=0, errors=0, skipped=0, deferred=37
failures: Initial client tests:8passed/1failed; legacy Identity request schema permits arbitrary user_id strings and the scripted selector returned an empty list for invalid input. Added pre-IO UUID subject validation and retained the negative regression:all9passed. Existing School/Identity response schemas already validate typed authority fields. Rule43 records inherited loose-schema handling.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
