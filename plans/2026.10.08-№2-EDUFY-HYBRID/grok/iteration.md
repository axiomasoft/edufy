# C4.2 — DEBT-ai B2c-privacy-school

base: 25bff68252c2de6c16cdad89a858b7c7e796bdc6; implementation: ce1b4ea40ecaaeca614650885c75a37cafec53e9; status: in_progress (item).
paths: contracts/school/http/v1/school-permission-reader.actor-ids-for.request.schema.json, contracts/school/http/v1/school-permission-reader.actor-ids-for.response.schema.json, contracts/school/http/v1/school-permission-reader.role-for.request.schema.json, contracts/school/http/v1/school-permission-reader.role-for.response.schema.json, modules/school/SchoolOrg/src/Presentation/Internal/SchoolPermissionHandlers.php, modules/school/SchoolOrg/tests/Feature/Boundary/SchoolPermissionWireTest.php, apps/school/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/school/http/v1/operations.json, modules/school/SchoolOrg/CONTEXT.md, modules/school/SchoolOrg/routes.php, modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php, modules/school/SchoolOrg/database/factories/RoomFactory.php
ledger: Five actual producer tests recorded; no pending promotion or frozen AI debt removal.

School publishes existing roleFor/actorIdsFor facts under the explicit school scope; Identity privacy integration follows.

local: php tools/bin/test school SchoolPermissionWireTest -> exit0,5passed,23assertions,0skipped. Native roleFor before HTTP; real School SQL with explicit Identity parent facts double; caller/scope and inactive/foreign staff negatives. Capabilities path inspected; provider school.identity_account_validation already available, no foreign capability enabled. After suite flake fix: php tools/bin/test school RoomOverlapModeTest|Inv13TeacherOverlapTest|Inv14StudentOverlapTest|LessonChangeOverlapTest ->exit0,10passed,14assertions,0skipped.
checks:
- `tools/vendor/bin/pint modules/school/SchoolOrg/src/Presentation/Internal/SchoolPermissionHandlers.php modules/school/SchoolOrg/tests/Feature/Boundary/SchoolPermissionWireTest.php modules/school/SchoolOrg/routes.php modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php modules/school/SchoolOrg/database/factories/RoomFactory.php`: exit0, 0.25s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/contracts compat --base-dir=storage/hybrid/C4.2/b2c-privacy-school-base-contracts`: exit0, 0.11s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.12s.
- `bash tools/bin/gate --only=school --suites`: exit0, 162.56s.
service-suites school: 18 suites, passed 17, no-tests 1, skeleton 0 (neither counted as passed), failed 0
school/SchoolOrg/unit: tests=7, passed=7, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/unit: tests=11, passed=11, failed=0, errors=0, skipped=0, deferred=0
school/Journal/unit: tests=10, passed=10, failed=0, errors=0, skipped=0, deferred=0
school/Analytics/unit: tests=6, passed=6, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/application: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/application: tests=134, passed=134, failed=0, errors=0, skipped=0, deferred=0
school/Timetable/application: tests=15, passed=15, failed=0, errors=0, skipped=0, deferred=0
school/Journal/application: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/application: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/integration: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/integration: tests=205, passed=205, failed=0, errors=0, skipped=0, deferred=1
school/Timetable/integration: tests=52, passed=52, failed=0, errors=0, skipped=0, deferred=0
school/Journal/integration: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/integration: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=0
failures: Patch context preflight rejected an app() versus provider $this->app->make() mismatch before mutation; read the actual binding line and applied the exact context. apply_patch validation prevented partial edits. No test/check failures. First gate g0202241013613 failed:Timetable integration51passed/1error, all SchoolOrg31passed. RoomOverlapModeTest created three rooms and Faker Room ### collided on Room130 under the real UNIQUE(school_id,name). Fixed the owning RoomFactory to name each default room with a UUID; ten affected invariant cases passed before repeating the scoped gate. No schema/test expectations weakened.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
