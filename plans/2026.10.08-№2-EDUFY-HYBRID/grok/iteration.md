# C4.2 — U7b legacy publication scope

base: 26a868e6b8c37687e495317dc1a9d28405bfe773; implementation: cc66b4bcc94c4bcdd8360309461dc8d992fb8c58; status: in_progress (item).
paths: modules/ai/AiCore/tests/Feature/Transport/OutboxScopeTest.php, packages/outbox/README.md, packages/outbox/src/Relay.php, plans/2026.10.08-№2-EDUFY-HYBRID/grok/units.md, plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md, plans/2026.10.08-№2-EDUFY-HYBRID/status.json, tools/bin/db, tools/tests/carrier-scope.php, tools/tests/db-clean-install.sh, tools/tests/delivery-fence.php, tools/tests/platform-delivery-fence.php
ledger: No pending promotion; native transport file still4 cases with fresh runner evidence. Existing 5/12-argument producer APIs preserved; no business payload or service HTTP schema changes. New 13-argument append adds explicit platform provenance; no backfill or duplicate upgrade.

Integration fences ambiguous legacy null-school publications before N/N-1 handlers. New append records explicit platform; existing APIs retained. Pending32 unchanged.

local: php tools/bin/test ai OutboxScopeTest:exit0,4passed/24assertions/0skipped/18deferred; SQL binding witness now includes explicit platform arg13. No new owner use-case or capability activation. Real integration+legacy negative tests are blocking C11/C12 clean-install checks.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Transport/OutboxScopeTest.php packages/outbox/src/Relay.php tools/tests/carrier-scope.php tools/tests/delivery-fence.php tools/tests/platform-delivery-fence.php`: exit0, 0.42s.
- `php tools/bin/contracts check`: exit0, 0.21s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.39s.
- `bash tools/bin/gate --only=academy,admin,ai,commerce,community,content,files,government,identity,learning,moderation,notifications,platform,public,school --suites`: exit0, 487.0s.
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
failures: Source-confirmed ambiguity: old shared writer could publish nonnull occurred_at and null school_id, and a receiver would treat it as platform. New producer provenance plus SQL lockdelivery quarantine prevent handler/inbox/ACK. No test failure yet; actual backend negative evidence is required before commit. Pre-gate stage refused a displayed quoted non-ASCII plan path (exit128); gate had not started. NUL-delimited Git path collection and pre-stage literal-path validation fix the cause. Reused unchanged green Pint/contracts/ledger/Deptrac facts with verified log/input digests; no service test was repeated for this staging-only issue.
not_run: Business Notifications delivery, real sandbox/provider, live owner commands, OS SIGKILL, closing/full and external exact-head CI. Non-school/platform E1 remains unavailable; old origins are retained, not reconstructed. Owner leaves user-principal/deferred protocol open.
rollback: revert this unit; keep durable pending work and compatible decoders.
