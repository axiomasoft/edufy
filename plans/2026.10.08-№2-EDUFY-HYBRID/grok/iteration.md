# C4.2 — U7b schemas

base: 42213a01636c3490fed05cecf680f39b24e3628a; implementation: 5c6a370d46bb52dc3932a4c204a7e8f9626c9b33; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/table-ownership-baseline.json, architecture/ledger/test-migration.json, modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php, modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php, modules/ai/AiCore/tests/Feature/Schema/AiCoreSchemaTest.php, modules/commerce/Billing/tests/Feature/Schema/BillingSchemaTest.php, tools/tests/static-arch/TenantBypassTest.php
ledger: probe --apply moved two pending:C4.2 rows with actual11/15 cases. Pending55=ai36/root12/commerce6/school1. Source A1 unchanged. Cross-owner FK assertions replaced by native-schema/opaque-reference assertions under ADR-006; not evidence of Journal commands or live owner reads.

AI11 and Billing15 native schema cases promoted by probe; external refs stay opaque. Real-commit tests rebuild before the next case.

local: php tools/bin/probe C4.2 ai --only=Schema/AiCoreSchemaTest.php --apply: first6red (166green,678assertions), then1red (171green,690assertions), then green172/172,695assertions; schema11cases. commerce --only=Schema/BillingSchemaTest.php --apply: firstBilling129/130,544assertions, Marketplace80/80,260assertions; repeatBilling130/130,544assertions, Marketplace80/80,260assertions; schema15cases. Both moved rows carry actual counts.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php modules/ai/AiCore/tests/Feature/Schema/AiCoreSchemaTest.php modules/commerce/Billing/tests/Feature/Schema/BillingSchemaTest.php tools/tests/static-arch/TenantBypassTest.php`: exit0, 0.19s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai,commerce --suites`: exit0, 151.75s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
ai/AiCore/integration: tests=172, passed=172, failed=0, errors=0, skipped=0, deferred=36
service-suites commerce: 9 suites, passed 8, no-tests 1, skeleton 0 (neither counted as passed), failed 0
commerce/Marketplace/unit: tests=2, passed=2, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/application: tests=130, passed=130, failed=0, errors=0, skipped=0, deferred=6
commerce/Marketplace/application: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
commerce/Billing/integration: tests=130, passed=130, failed=0, errors=0, skipped=0, deferred=6
commerce/Marketplace/integration: tests=80, passed=80, failed=0, errors=0, skipped=0, deferred=0
failures: AI probe exposed real-commit fixture contamination: RefreshDatabase process flag stayed migrated after committed rows. Teardown now invalidates that flag, so next case rebuilds; rollback safe constraints unchanged. Follow-up artifact case lacked current owner erasure/consent facts: reused existing doubles. Commerce FK expectation omitted the legitimate self-reference chain; inspected migration and added sorted explicit native targets. EnsureTaskPartitions whereRaw replaced by equivalent builder predicate without changing current-schema restriction. First gate g0331211395398 failed TableOwnership because two retired foreign-SQL pins remained. Removed exactly BillingSchema ai_tasks/set_definitions pins; removed resolved EnsureTaskPartitions whereRaw pin. php tools/tests/static-arch/run.php ->exit0,14rules0fail0errors. Gate g0332281399224: AI6/6 suites green; Billing application129/130 failed because rollback unconditionally restored Marketplace FK in narrowed Billing closure (mkt_purchases absent). Integration130/130 and Marketplace80/80 green. Conditional native dependency handling uses actual local table presence; Billing rollback/reapply always executes.
not_run: Real Commerce/LLM sandbox and live Journal owner command unchanged/unverified. Detached closing/full still awaits owner-created writable /workspace; mirror ci-gate billing blocked. No DB schema changed by this unit.
rollback: revert this unit; keep durable pending work and compatible decoders.
