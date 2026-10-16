# C4.2 — DEBT-school-commerce

base: eb57ba50ad8ee35fb9e8d17d75529cc80cea6564; implementation: 6d4efc2870d7cd61c4fc2739891e8fc974971890; status: in_progress (item).
paths: apps/school/service.json, architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/commerce/http/v1/operations.json, modules/school/Analytics/CONTEXT.md, modules/school/Analytics/src/AnalyticsServiceProvider.php, modules/school/Analytics/src/Application/Ports/Commerce/BalanceCheckpointData.php, modules/school/Analytics/src/Application/Ports/Commerce/CreditAccountResolver.php, modules/school/Analytics/src/Application/Ports/Commerce/CreditEntryData.php, modules/school/Analytics/src/Application/Ports/Commerce/CreditEntryType.php, modules/school/Analytics/src/Application/Ports/Commerce/CreditGateSubject.php, modules/school/Analytics/src/Application/Ports/Commerce/CreditLedgerQuery.php, modules/school/Analytics/src/Infrastructure/Clients/Commerce/HttpSchoolCreditActivity.php, modules/school/Analytics/src/Infrastructure/Unavailable/CommerceCreditAccountResolver.php, modules/school/Analytics/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php, modules/school/Analytics/tests/Feature/CommerceActivityClientTest.php
ledger: Retired9frozen School Commerce entries; by_operation distinguishes actual2API reads and7removed methods. Current13links narrowed by original symbol, app consumes and owner consumer metadata updated; original A1 unchanged. New test row11actual passes; pending:C4.2 still57.

Analytics uses two current Commerce reads with local bounded iteration; seven unused methods and all nine frozen debts retired. Native calculation preserved.

local: php tools/bin/test school CommerceActivityClientTest ->exit0,11passed,19assertions,0skipped. Actual BillingSource before broader gate over existing owner HTTP double; multipage, late failure, budget/stagnant cursor, snapshot/account/date/type corruption, missing/no-grant result, scope and configured/fallback bindings. Middleware only scripts the next owner-double plan; no reply bypasses its real schema/auth kernel.
checks:
- `tools/vendor/bin/pint modules/school/Analytics/src/AnalyticsServiceProvider.php modules/school/Analytics/src/Application/Ports/Commerce/CreditAccountResolver.php modules/school/Analytics/src/Application/Ports/Commerce/CreditEntryData.php modules/school/Analytics/src/Application/Ports/Commerce/CreditEntryType.php modules/school/Analytics/src/Application/Ports/Commerce/CreditGateSubject.php modules/school/Analytics/src/Application/Ports/Commerce/CreditLedgerQuery.php modules/school/Analytics/src/Infrastructure/Clients/Commerce/HttpSchoolCreditActivity.php modules/school/Analytics/src/Infrastructure/Unavailable/CommerceCreditAccountResolver.php modules/school/Analytics/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php modules/school/Analytics/tests/Feature/CommerceActivityClientTest.php`: exit0, 0.29s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=school --suites`: exit0, 152.99s.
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
failures: none; eleven local cases passed on first run.
not_run: Actual external Commerce/LLM sandbox (absent), live owner-chain routing/OS SIGKILL, closing/full and mirror ci-gate (billing blocked). No live acceptance is inferred from doubles.
rollback: revert this unit; keep durable pending work and compatible decoders.
