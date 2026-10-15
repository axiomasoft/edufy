# C4.2 — DEBT-ai B2c-member-school

base: 8281cf42102ed2b305e87d46820807e380ab7d0c; implementation: 537992d7260d72050efe47a0c56a47d66b79fb8b; status: in_progress (item).
paths: contracts/school/http/v1/school-membership-reader.active-staff-user-ids.request.schema.json, contracts/school/http/v1/school-membership-reader.active-staff-user-ids.response.schema.json, contracts/school/http/v1/school-membership-reader.admin-director-staff-user-ids.request.schema.json, contracts/school/http/v1/school-membership-reader.admin-director-staff-user-ids.response.schema.json, contracts/school/http/v1/school-membership-reader.in-school.request.schema.json, contracts/school/http/v1/school-membership-reader.in-school.response.schema.json, contracts/school/http/v1/school-membership-reader.school-ids.request.schema.json, contracts/school/http/v1/school-membership-reader.school-ids.response.schema.json, modules/school/SchoolOrg/src/Presentation/Internal/SchoolMembershipHandlers.php, modules/school/SchoolOrg/tests/Feature/Boundary/SchoolMembershipWireTest.php, apps/school/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/school/http/v1/operations.json, modules/school/SchoolOrg/CONTEXT.md, modules/school/SchoolOrg/routes.php, modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php
ledger: Added native School component evidence (6 passed); no pending promotion or AI debt retirement yet.

School publishes four existing membership reads with tenant/caller validation; Identity facade and AI consumer remain separate.

local: php tools/bin/test school SchoolMembershipWireTest -> exit0,6 passed,23 assertions,0 skipped; native selector then real HTTP/SQL facts and negative boundaries.
checks:
- `tools/vendor/bin/pint modules/school/SchoolOrg/src/Presentation/Internal/SchoolMembershipHandlers.php modules/school/SchoolOrg/tests/Feature/Boundary/SchoolMembershipWireTest.php modules/school/SchoolOrg/routes.php modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`: exit0, 0.27s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-member-school-base-contracts`: exit0, 0.12s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=school --suites`: exit0, 147.72s.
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
failures: Initial scoped runner stopped before tests on Pint style. Ran Pint then all six cases passed; existing runner preflight is the systemic guard.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
