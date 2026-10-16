# C4.2 — U7b consent ceiling

base: 69069d2baa0833ff0b86b655f227a6650ac49f1f; implementation: 7019931481d9495f6795a1c3cb4349e086b40fc0; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php, modules/ai/AiCore/tests/Feature/Interactive/ConsentCeilingTest.php, modules/ai/AiCore/tests/Support/InteractiveWorld.php, modules/ai/AiCore/tests/Support/biometric-fixtures.php
ledger: ConsentCeiling moved only via probe --apply actual6cases. Existing biometricEvent/intent fixture moved into own support with actual consumer6+6 facts; original event suite unchanged green. Pending43=ai28/root8/commerce6/school1. No real event transport or Content publication/selection claim.

Consent ceiling6 promoted with committed revocation worker and typed owner facts; current-schema metadata scan is nonempty. Pending43 remain.

local: capabilities path ai InteractiveConsentGate::assertBaseConsent, ResolveConsentCeiling::maximum, ApplyBiometricConsentRevocations::execute ->exit0; strict preflight checker found no OFF native flags; no cap enabled. php tools/bin/probe C4.2 ai --only=Interactive/ConsentCeilingTest.php --apply ->exit0,232passed,935assertions,0skipped,28deferred. Actual ceiling6 and existing biometric-event6 green on first run.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php modules/ai/AiCore/tests/Feature/Interactive/ConsentCeilingTest.php modules/ai/AiCore/tests/Support/InteractiveWorld.php modules/ai/AiCore/tests/Support/biometric-fixtures.php`: exit0, 0.25s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 72.16s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=232, passed=232, failed=0, errors=0, skipped=0, deferred=28
ai/AiCore/integration: tests=232, passed=232, failed=0, errors=0, skipped=0, deferred=28
failures: none in test/gate preflight. Inspection found a latent vacuous metadata assertion: hard-coded public schema could scan no AI columns. It now resolves current_schema(), requires nonempty column discovery and filters exact forbidden-name patterns in PHP; whereRaw removed. Revocation test asserts an initial Hybrid state and invokes actual local committed-intent worker instead of relying on the removed in-process relay.
not_run: Live Identity event transport, actual Content publication/clip ordering, real avatar/voice/LLM providers and OS SIGKILL remain unverified. No instant cross-service revocation promise. Closing/full still awaits writable /workspace; mirror CI billing blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
