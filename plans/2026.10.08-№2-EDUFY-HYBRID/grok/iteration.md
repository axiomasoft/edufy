# C4.2 — U7b media ladder

base: 7efc69485b57db88bc7aa98ce846bedbbf4ce6a6; implementation: f4631862fa1360c0a0e1f02d88c66d70b2002b5c; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/ai/AiCore/tests/Feature/Interactive/MediaLadderTest.php
ledger: MediaLadder moved via probe --apply actual9passed; original file ten cases split into nine consumer cases and one actual Content selection case (c3d97903). Pending42=ai27/root8/commerce6/school1.

Media ladder9 promoted with typed Content facts and native audit; former ordering case runs on Content. Pending42 remain.

local: capabilities path ai DegradeMode::forNetwork/UpgradeMode::restore: enabled only two native guards; StartSession::execute/createFromTransition and ResolveStartMode::execute/consentCeiling preflight ready, existing InteractiveWorld supplies adapters. workspace manifest --write and strict report checker exit0. php tools/bin/probe C4.2 ai --only=Interactive/MediaLadderTest.php --apply: exit0,241passed,974assertions,0skipped,27deferred; media9passed.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Interactive/MediaLadderTest.php`: exit0, 0.13s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 72.77s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=241, passed=241, failed=0, errors=0, skipped=0, deferred=27
ai/AiCore/integration: tests=241, passed=241, failed=0, errors=0, skipped=0, deferred=27
failures: No test failure. Preflight report reader initially received default text instead of JSON and stopped before tests; reports regenerated with --json and rule62 strict checker passed before execution. No capabilities or tests bypassed.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
