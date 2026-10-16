# C4.2 — DEBT-school-commerce producer

base: 8a54b539d1c230944db65b9892b74b49e737f455; implementation: 9bbf9b1851ad1ed031c240cf632888546a3d1725; status: in_progress (item).
paths: apps/commerce/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/commerce/http/v1/credit-account-resolver.resolve.request.schema.json, contracts/commerce/http/v1/credit-account-resolver.resolve.response.schema.json, contracts/commerce/http/v1/credit-ledger-query.entries-for.request.schema.json, contracts/commerce/http/v1/credit-ledger-query.entries-for.response.schema.json, contracts/commerce/http/v1/operations.json, modules/commerce/Billing/CONTEXT.md, modules/commerce/Billing/routes.php, modules/commerce/Billing/src/Application/Ledger/ReadSchoolCreditActivity.php, modules/commerce/Billing/src/BillingServiceProvider.php, modules/commerce/Billing/src/Presentation/Internal/SchoolCreditReadHandlers.php, modules/commerce/Billing/tests/Feature/Ledger/SchoolCreditReadWireTest.php
ledger: Added one owner operation for entriesFor pages, activated the unserved draft school resolver with explicit draft waiver, staged provides/schemas and6actual producer tests. No frozen School debt or pending test promoted yet.

Commerce serves existing school account and immutable ledger facts with bounded frozen-sequence pages; School client/retirement follows.

local: php tools/bin/test commerce SchoolCreditReadWireTest ->exit0,6passed,36assertions,0skipped; Billing7deferred unchanged. Native use-case and real ledger grant/consume/purchase before HTTP; append between pages, scope/account/caller denial, invalid/bounded windows and all active routes. Read/fixture capability paths showed available owning Commerce guards only; no capability changed.
checks:
- `tools/vendor/bin/pint modules/commerce/Billing/routes.php modules/commerce/Billing/src/Application/Ledger/ReadSchoolCreditActivity.php modules/commerce/Billing/src/BillingServiceProvider.php modules/commerce/Billing/src/Presentation/Internal/SchoolCreditReadHandlers.php modules/commerce/Billing/tests/Feature/Ledger/SchoolCreditReadWireTest.php`: exit0, 0.29s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/school-commerce-producer-base-contracts`: exit0, 0.11s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=commerce --suites`: exit0, 105.43s.
service-suites commerce: 9 suites, passed 8, no-tests 1, skeleton 0 (neither counted as passed), failed 0
commerce/Marketplace/unit: tests=2, passed=2, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/application: tests=115, passed=115, failed=0, errors=0, skipped=0, deferred=7
commerce/Marketplace/application: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/integration: tests=115, passed=115, failed=0, errors=0, skipped=0, deferred=7
commerce/Marketplace/integration: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
failures: Initial contracts preflight rejected a numeric schema regex containing a backslash under the existing no-PHP/backslash wire guard. Replaced it with equivalent [0-9] and [.] character classes before tests; retained the guard. Six local cases passed on first test run. Rule49 records the supported pattern form.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
