# C4.2 — DEBT-ai B2c-member-identity

base: f9d7cfaddaceb1be277f4daf1fb1941387b86a24; implementation: e4be34b49679707fba3817854d3402fe67d08141; status: in_progress (item).
paths: modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolMembershipReader.php, modules/identity/Identity/src/Presentation/Internal/SchoolMembershipHandlers.php, modules/identity/Identity/tests/Feature/SchoolMembershipWireTest.php, apps/identity/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/identity/http/v1/operations.json, contracts/identity/http/v1/school-membership-reader.active-staff-user-ids.response.schema.json, contracts/identity/http/v1/school-membership-reader.admin-director-staff-user-ids.response.schema.json, contracts/identity/http/v1/school-membership-reader.in-school.response.schema.json, contracts/identity/http/v1/school-membership-reader.school-ids.response.schema.json, contracts/school/http/v1/operations.json, contracts/school/http/v1/school-membership-reader.active-staff-user-ids.response.schema.json, contracts/school/http/v1/school-membership-reader.admin-director-staff-user-ids.response.schema.json, contracts/school/http/v1/school-membership-reader.in-school.response.schema.json, contracts/school/http/v1/school-membership-reader.school-ids.response.schema.json, modules/identity/Identity/CONTEXT.md, modules/identity/Identity/routes.php, modules/identity/Identity/src/IdentityServiceProvider.php, modules/identity/Identity/src/Infrastructure/Composition/UnavailableSchoolMembershipReader.php
ledger: Eight factual Identity tests and four newly identified Identity-to-School api links; six frozen AI B2 debts and 57 pending rows remain unchanged.

Identity membership facade reads School over HTTP; response lists are typed, scopes and availability stay explicit. AI consumer remains separate.

local: php tools/bin/test identity SchoolMembershipWireTest -> exit0,8passed,25assertions,0skipped; configured provider, direct adapter then facade, typed corruption, scope/caller denial and absent transport.
checks:
- `tools/vendor/bin/pint modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolMembershipReader.php modules/identity/Identity/src/Presentation/Internal/SchoolMembershipHandlers.php modules/identity/Identity/tests/Feature/SchoolMembershipWireTest.php modules/identity/Identity/routes.php modules/identity/Identity/src/IdentityServiceProvider.php modules/identity/Identity/src/Infrastructure/Composition/UnavailableSchoolMembershipReader.php`: exit0, 0.29s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-member-identity-base-contracts/contracts`: exit0, 0.12s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=school,identity --suites`: exit0, 200.12s.
service-suites school: 18 suites, passed 17, no-tests 1, skeleton 0 (neither counted as passed), failed 0
school/SchoolOrg/unit: tests=7, passed=7, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/unit: tests=11, passed=11, failed=0, errors=0, skipped=0, deferred=0
school/Journal/unit: tests=10, passed=10, failed=0, errors=0, skipped=0, deferred=0
school/Analytics/unit: tests=6, passed=6, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/application: tests=26, passed=26, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/application: tests=134, passed=134, failed=0, errors=0, skipped=0, deferred=0
school/Timetable/application: tests=15, passed=15, failed=0, errors=0, skipped=0, deferred=0
school/Journal/application: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/application: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/integration: tests=26, passed=26, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/integration: tests=205, passed=205, failed=0, errors=0, skipped=0, deferred=1
school/Timetable/integration: tests=52, passed=52, failed=0, errors=0, skipped=0, deferred=0
school/Journal/integration: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/integration: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=65, passed=65, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=65, passed=65, failed=0, errors=0, skipped=0, deferred=0
failures: First local test: 7passed/1failed because the explicit-platform negative case had no TenantContext at all; the tenant guard correctly threw LogicException. Test now distinguishes absent context from explicit platform and tests both. Manual compat first returned exit0/nothing-to-compare because --base-dir named snapshot parent; corrected to contracts root:217ops/47events,breaking0. Added recorder assertions for _shared and nonzero compared_operations plus rule42. Earlier School compat evidence inspected:213ops/47events actually compared, no invalid PASS.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
