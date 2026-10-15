# C4.2 — DEBT-ai B2c-unused

base: 938857b03f93bea34949549296f0f5caaa19d2a1; implementation: 32b8920799557077d407fe149fb05f749d851026; status: in_progress (item).
paths: modules/ai/AiCore/src/Application/Ports/Identity/ConsentService.php, modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityConsentService.php, modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpConsentService.php, apps/ai/service.json, contracts/identity/http/v1/operations.json, architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json
ledger: Two closed consent-write debt entries retired as removed; current by_operation dispositions updated. No pending test promoted.

Retired unused AI grant/revoke ports after relay removal; Identity retains consent ownership. Eight B2 entries remain.

local: No new test for unreachable consumer method removal; gate suites verify existing implementations/callers. Source inspection found only two adapter delegations, no AI production mutation caller.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Ports/Identity/ConsentService.php modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityConsentService.php modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpConsentService.php`: exit0, 0.16s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.11s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 87.27s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=114, passed=114, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=114, passed=114, failed=0, errors=0, skipped=0, deferred=37
failures: Initial contracts preflight exit1,94errors: 47 current whole-interface ledger mappings still named removed grant/revoke operations. Narrowed only runtime_links.a5_1 current contract lists to the three used reads; A1 source ledger untouched. Initial failure log retained. Rule40 prevents stale consumed-op references; Pint evidence reused because PHP bytes did not change.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
