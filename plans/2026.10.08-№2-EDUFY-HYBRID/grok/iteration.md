# C4.2 — U7b shared carrier origin

base: 35765be1d66273b4856a95821393ba20f5c62ab8; implementation: aec8bf3861982e31597d3e51b3b15f0c5e3dddea; status: in_progress (item).
paths: architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php, modules/ai/AiCore/tests/Feature/Transport/OutboxScopeTest.php, modules/ai/AiCore/tests/Support/CommittedRunDatabase.php, modules/commerce/Billing/tests/Feature/Ledger/LedgerConcurrencyTest.php, modules/commerce/Billing/tests/Feature/Webhooks/WebhookConcurrencyTest.php, modules/commerce/Marketplace/tests/Feature/AuthorPayoutConcurrencyTest.php, modules/files/Files/tests/Feature/FileLifecycleTest.php, modules/identity/Identity/tests/Feature/AuditedContingentReadTest.php, modules/identity/Identity/tests/Feature/CanonicalAccountConcurrencyTest.php, modules/identity/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php, modules/identity/Identity/tests/Feature/Onboarding/SettingsSchoolOnboardingServiceTest.php, modules/moderation/Moderation/tests/Feature/PendingSnapshotAccessTest.php, modules/school/Contingent/tests/Feature/Enrollment/ConcurrentEnrollmentTest.php, modules/school/Contingent/tests/Feature/Transfer/TransferBoundaryTest.php, modules/school/Contingent/tests/Feature/Transfer/TransferRaceTest.php, modules/school/Contingent/tests/Integration/Documents/DocumentAuthorizationTest.php, modules/school/Contingent/tests/Integration/Documents/StudentDocumentsTest.php, modules/school/Journal/tests/Feature/FinalizedStatementTest.php, modules/school/SchoolOrg/tests/Feature/ClassGroupMembershipConcurrencyTest.php, packages/outbox/README.md, packages/outbox/database/migrations/2026_10_16_100000_preserve_carrier_origin_scope.php, packages/outbox/src/CarrierScope.php, packages/outbox/src/LocalAuditWriter.php, packages/outbox/src/OutboxWriter.php, packages/outbox/src/Relay.php, packages/testing/src/CommittedDatabase.php, tools/bin/db, tools/tests/carrier-scope.php, tools/tests/db-clean-install.sh
ledger: No pending promotion or business delivery disposition; source transport defect prerequisite for C4.2 crisis receipt. Same existing 12-argument integration ABI, business payload unchanged. Shared technical package affects all services; generated workspace catalogs unchanged.

Shared carrier records explicit origin; relay restores school/platform and retains unknown origins. Technical scope evidence only; pending32 unchanged.

local: php tools/bin/test ai OutboxScopeTest: red1failed/1passed/6assertions reproduced null school binding; green4passed/22assertions/0skip. Actual SQL append binding capture before IO preserves all guard hooks. Legacy/unsupported/invalid origins retained with no append; rollback refuses discarding an unpublished origin. Native technical event is not an owner use-case; no capabilities enabled or foreign owner executable loaded. Additional real runtime integration witness is blocking C11 of db-clean-install, fixture effect only. Regression repair: php tools/bin/test ai BiometricConsentEventTest exit0,6passed/19assertions; no business assertions changed.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php modules/ai/AiCore/tests/Feature/Transport/OutboxScopeTest.php modules/ai/AiCore/tests/Support/CommittedRunDatabase.php modules/commerce/Billing/tests/Feature/Ledger/LedgerConcurrencyTest.php modules/commerce/Billing/tests/Feature/Webhooks/WebhookConcurrencyTest.php modules/commerce/Marketplace/tests/Feature/AuthorPayoutConcurrencyTest.php modules/files/Files/tests/Feature/FileLifecycleTest.php modules/identity/Identity/tests/Feature/AuditedContingentReadTest.php modules/identity/Identity/tests/Feature/CanonicalAccountConcurrencyTest.php modules/identity/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php modules/identity/Identity/tests/Feature/Onboarding/SettingsSchoolOnboardingServiceTest.php modules/moderation/Moderation/tests/Feature/PendingSnapshotAccessTest.php modules/school/Contingent/tests/Feature/Enrollment/ConcurrentEnrollmentTest.php modules/school/Contingent/tests/Feature/Transfer/TransferBoundaryTest.php modules/school/Contingent/tests/Feature/Transfer/TransferRaceTest.php modules/school/Contingent/tests/Integration/Documents/DocumentAuthorizationTest.php modules/school/Contingent/tests/Integration/Documents/StudentDocumentsTest.php modules/school/Journal/tests/Feature/FinalizedStatementTest.php modules/school/SchoolOrg/tests/Feature/ClassGroupMembershipConcurrencyTest.php packages/outbox/database/migrations/2026_10_16_100000_preserve_carrier_origin_scope.php packages/outbox/src/CarrierScope.php packages/outbox/src/LocalAuditWriter.php packages/outbox/src/OutboxWriter.php packages/outbox/src/Relay.php packages/testing/src/CommittedDatabase.php tools/tests/carrier-scope.php`: exit0, 0.88s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=academy,admin,ai,commerce,community,content,files,government,identity,learning,moderation,notifications,platform,public,school --suites`: exit0, 514.31s.
service-suites academy: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
academy/Clubs/unit: tests=9, passed=9, failed=0, errors=0, skipped=0, deferred=0
academy/Clubs/application: tests=78, passed=78, failed=0, errors=0, skipped=0, deferred=3
academy/Clubs/integration: tests=78, passed=78, failed=0, errors=0, skipped=0, deferred=3
service-suites admin: 3 suites, passed 3, no-tests 0, skeleton 0 (neither counted as passed), failed 0
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=288, passed=288, failed=0, errors=0, skipped=0, deferred=18
ai/AiCore/integration: tests=288, passed=288, failed=0, errors=0, skipped=0, deferred=18
service-suites commerce: 9 suites, passed 8, no-tests 1, skeleton 0 (neither counted as passed), failed 0
commerce/Marketplace/unit: tests=2, passed=2, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/application: tests=130, passed=130, failed=0, errors=0, skipped=0, deferred=6
commerce/Marketplace/application: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/integration: tests=130, passed=130, failed=0, errors=0, skipped=0, deferred=6
commerce/Marketplace/integration: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
service-suites community: 9 suites, passed 7, no-tests 2, skeleton 0 (neither counted as passed), failed 0
community/Social/unit: tests=5, passed=5, failed=0, errors=0, skipped=0, deferred=0
community/Messenger/unit: tests=5, passed=5, failed=0, errors=0, skipped=0, deferred=0
community/Social/application: tests=8, passed=8, failed=0, errors=0, skipped=0, deferred=6
community/Social/integration: tests=8, passed=8, failed=0, errors=0, skipped=0, deferred=6
service-suites content: 9 suites, passed 6, no-tests 0, skeleton 3 (neither counted as passed), failed 0
content/ContentStudio/unit: tests=1, passed=1, failed=0, errors=0, skipped=0, deferred=1
content/ContentStudio/application: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=23
content/ContentStudio/integration: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=23
service-suites files: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
files/Files/application: tests=16, passed=16, failed=0, errors=0, skipped=0, deferred=0
files/Files/integration: tests=16, passed=16, failed=0, errors=0, skipped=0, deferred=0
service-suites government: 8 suites, passed 8, no-tests 0, skeleton 0 (neither counted as passed), failed 0
government/Government/unit: tests=22, passed=22, failed=0, errors=0, skipped=0, deferred=0
government/Government/application: tests=3, passed=3, failed=0, errors=0, skipped=0, deferred=9
government/Government/application: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=9
government/Government/integration: tests=3, passed=3, failed=0, errors=0, skipped=0, deferred=9
government/Government/integration: tests=23, passed=23, failed=0, errors=0, skipped=0, deferred=9
service-suites identity: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
identity/Identity/application: tests=83, passed=83, failed=0, errors=0, skipped=0, deferred=0
identity/Identity/integration: tests=83, passed=83, failed=0, errors=0, skipped=0, deferred=0
service-suites learning: 6 suites, passed 5, no-tests 0, skeleton 1 (neither counted as passed), failed 0
learning/Tutoring/application: tests=3, passed=3, failed=0, errors=0, skipped=0, deferred=1
learning/Tutoring/integration: tests=3, passed=3, failed=0, errors=0, skipped=0, deferred=1
service-suites moderation: 6 suites, passed 5, no-tests 1, skeleton 0 (neither counted as passed), failed 0
moderation/Moderation/application: tests=50, passed=50, failed=0, errors=0, skipped=0, deferred=0
moderation/Moderation/integration: tests=50, passed=50, failed=0, errors=0, skipped=0, deferred=0
service-suites notifications: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
notifications/Notifications/unit: tests=4, passed=4, failed=0, errors=0, skipped=0, deferred=0
notifications/Notifications/application: tests=20, passed=20, failed=0, errors=0, skipped=0, deferred=9
notifications/Notifications/integration: tests=20, passed=20, failed=0, errors=0, skipped=0, deferred=9
service-suites platform: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
platform/Platform/unit: tests=4, passed=4, failed=0, errors=0, skipped=0, deferred=0
platform/Platform/application: tests=99, passed=99, failed=0, errors=0, skipped=0, deferred=0
platform/Platform/integration: tests=99, passed=99, failed=0, errors=0, skipped=0, deferred=0
service-suites public: 6 suites, passed 3, no-tests 3, skeleton 0 (neither counted as passed), failed 0
service-suites school: 18 suites, passed 17, no-tests 1, skeleton 0 (neither counted as passed), failed 0
school/SchoolOrg/unit: tests=7, passed=7, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/unit: tests=11, passed=11, failed=0, errors=0, skipped=0, deferred=0
school/Journal/unit: tests=10, passed=10, failed=0, errors=0, skipped=0, deferred=0
school/Analytics/unit: tests=6, passed=6, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/application: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/application: tests=141, passed=141, failed=0, errors=0, skipped=0, deferred=0
school/Timetable/application: tests=15, passed=15, failed=0, errors=0, skipped=0, deferred=0
school/Journal/application: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/application: tests=34, passed=34, failed=0, errors=0, skipped=0, deferred=0
school/SchoolOrg/integration: tests=31, passed=31, failed=0, errors=0, skipped=0, deferred=0
school/Contingent/integration: tests=212, passed=212, failed=0, errors=0, skipped=0, deferred=1
school/Timetable/integration: tests=52, passed=52, failed=0, errors=0, skipped=0, deferred=0
school/Journal/integration: tests=144, passed=144, failed=0, errors=0, skipped=0, deferred=1
school/Analytics/integration: tests=34, passed=34, failed=0, errors=0, skipped=0, deferred=0
failures: Native red test reproduced lost school_id (1failed/1passed). Persisted explicit origin fixes it; missing/unsupported legacy origin retained rather than inferred platform. Inspected direct audit/Files K2 writers and retained narrow old-schema-compatible column grants. Full typed non-school integration and origin-less already published legacy rows remain unsupported, not reconstructed or acknowledged by this proof. Fast ledger rejected unregistered new test; registered pending then promoted only via probe --apply. A row-editor API was initially miscalled; no file was written, and a subsequent empty probe yielded zero evidence. Corrected orchestration uses checked subprocess plus assertions before/after probe; no counts claimed for that empty call. Gate g0645072150842 stopped suites-ai: 287passed/1error in both application and integration; DatabaseMigrations teardown attempted down() with committed unpublished biometric audit events. Preserved the rollback guard. Generalized the already used committed-run RefreshDatabase strategy into technical Edufy\Testing\CommittedDatabase and replaced active non-platform real-commit DatabaseMigrations fixtures (not migration-specific schema tests), resetting migrated-state before next case. All affected services rerun because shared testing/outbox chassis changed.
not_run: Business Notifications receipt, real providers/sandbox, live owner commands, OS SIGKILL, full typed E1 beyond existing school/platform ABI, legacy origin reconstruction, item closing/full. Owner-principal/deferred authorization and old monetary repair questions unresolved.
rollback: revert this unit; keep durable pending work and compatible decoders.
