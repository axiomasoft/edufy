# C4.2 — DEBT-ai B2c-crisis-school

base: 9010c7222355238f2cbb6a827059826ef241c8bd; implementation: 448f40ac97f9d13c57aa9395839a8bf10a0bdaaa; status: in_progress (item).
paths: apps/identity/bootstrap/catalog/capabilities.json, apps/school/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, contracts/school/http/v1/crisis-stakeholder-reader.recipient-user-ids.request.schema.json, contracts/school/http/v1/crisis-stakeholder-reader.recipient-user-ids.response.schema.json, contracts/school/http/v1/operations.json, modules/school/Contingent/CONTEXT.md, modules/school/Contingent/src/Application/Ports/Identity/CrisisStakeholderReader.php, modules/school/Contingent/src/ContingentServiceProvider.php, modules/school/Contingent/src/Contracts/CrisisStakeholderReader.php, modules/school/Contingent/src/Infrastructure/CrisisStakeholderEloquentReader.php, modules/school/Contingent/src/Presentation/Internal/CrisisStakeholderWireHandler.php, modules/school/Contingent/tests/Feature/Boundary/CrisisStakeholderWireTest.php, modules/school/SchoolOrg/routes.php
ledger: New producer test row:7actual passes. Native Contingent reader moved from misleading Identity-port namespace to owning Contracts; no AI frozen debt retired and pending:C4.2 remains57.

School serves native crisis recipients only for a currently enrolled subject; parent outage stays unavailable. Identity facade/AI consumer remain.

local: php tools/bin/test school CrisisStakeholderWireTest ->exit0,7passed,21assertions,0skipped; Contingent reports1unchanged deferred. Direct native use-case before HTTP, foreign/unknown subject parent privacy, current staff/duplicate/unknown roles, invalid scope/payload/caller and explicit parent-owner outage.
checks:
- `tools/vendor/bin/pint modules/school/Contingent/src/ContingentServiceProvider.php modules/school/Contingent/src/Contracts/CrisisStakeholderReader.php modules/school/Contingent/src/Infrastructure/CrisisStakeholderEloquentReader.php modules/school/Contingent/src/Presentation/Internal/CrisisStakeholderWireHandler.php modules/school/Contingent/tests/Feature/Boundary/CrisisStakeholderWireTest.php modules/school/SchoolOrg/routes.php`: exit0, 0.39s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-crisis-school-base-contracts`: exit0, 0.11s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.11s.
- `bash tools/bin/gate --only=school,identity --suites`: exit0, 201.87s.
service-suites school: 18 suites, passed 17, no-tests 1, skeleton 0 (neither counted as passed), failed 0
school/SchoolOrg/unit: tests=7, passed=7, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/unit: tests=11, passed=11, failed=0, errors=0, skipped=0, deferred=0
school/Journal/unit: tests=10, passed=10, failed=0, errors=0, skipped=0, deferred=0
school/Analytics/unit: tests=6, passed=6, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/application: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/application: tests=141, passed=141, failed=0, errors=0, skipped=0, deferred=0
school/Timetable/application: tests=15, passed=15, failed=0, errors=0, skipped=0, deferred=0
school/Journal/application: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/application: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/integration: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/integration: tests=212, passed=212, failed=0, errors=0, skipped=0, deferred=1
school/Timetable/integration: tests=52, passed=52, failed=0, errors=0, skipped=0, deferred=0
school/Journal/integration: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/integration: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=75, passed=75, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=75, passed=75, failed=0, errors=0, skipped=0, deferred=0
failures: First local run:5passed/1error. Legacy ServiceCatalog::requireCapability(school.identity.parent_relationships) checked an Identity-owned flag absent from School catalog, despite the already configured parent wire adapter. Removed this obsolete guard and its only unused declaration, regenerated Identity catalog; did not enable a foreign capability or broaden catalog projection. Added parent-owner-outage regression and rule46; seven affected cases passed.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
