# C4.2 — DEBT-ai B2c-crisis-identity

base: 6ff4ee2dc0b2898d4f4509c0d17fba0d580615ab; implementation: 9500cb4eb27d5da0dd572d33598d74a072e6a8a8; status: in_progress (item).
paths: apps/identity/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/identity/http/v1/crisis-stakeholder-reader.recipient-user-ids.request.schema.json, contracts/identity/http/v1/crisis-stakeholder-reader.recipient-user-ids.response.schema.json, contracts/identity/http/v1/operations.json, contracts/school/http/v1/operations.json, modules/identity/Identity/CONTEXT.md, modules/identity/Identity/routes.php, modules/identity/Identity/src/Application/Ports/School/CrisisStakeholderReader.php, modules/identity/Identity/src/IdentityServiceProvider.php, modules/identity/Identity/src/Infrastructure/Clients/School/HttpCrisisStakeholderReader.php, modules/identity/Identity/src/Infrastructure/Unavailable/SchoolCrisisStakeholderReader.php, modules/identity/Identity/src/Presentation/Internal/CrisisStakeholderHandlers.php, modules/identity/Identity/tests/Feature/CrisisStakeholderWireTest.php
ledger: Eight factual facade/client tests; new consumer-owned School port and current api link/by_operation. Source A1 unchanged; pending57 and last AI frozen B2 debt remain.

Identity crisis facade reads authoritative School facts over HTTP with typed UUID/roles and explicit scope. AI consumer follows.

local: php tools/bin/test identity CrisisStakeholderWireTest ->exit0,8passed,20assertions,0skipped. Native configured adapter before HTTP; current recipients/empty, dependency outage, malformed references, invalid scope/payload/caller and missing configuration tested.
checks:
- `tools/vendor/bin/pint modules/identity/Identity/routes.php modules/identity/Identity/src/Application/Ports/School/CrisisStakeholderReader.php modules/identity/Identity/src/IdentityServiceProvider.php modules/identity/Identity/src/Infrastructure/Clients/School/HttpCrisisStakeholderReader.php modules/identity/Identity/src/Infrastructure/Unavailable/SchoolCrisisStakeholderReader.php modules/identity/Identity/src/Presentation/Internal/CrisisStakeholderHandlers.php modules/identity/Identity/tests/Feature/CrisisStakeholderWireTest.php`: exit0, 0.27s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-crisis-identity-base-contracts`: exit0, 0.11s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=identity --suites`: exit0, 122.67s.
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=83, passed=83, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=83, passed=83, failed=0, errors=0, skipped=0, deferred=0
failures: No local test failures. Ledger diff preflight detected3934 changed lines for one new by_operation entry: raw value column was mistaken for property indentation. Verified intended semantics against HEAD, restored original bytes and inserted only4lines; added a validated append-only object helper and rule47. No business checks rerun for the formatting-only correction.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
