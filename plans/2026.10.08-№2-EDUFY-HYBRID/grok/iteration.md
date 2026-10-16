# C4.2 — U7b crisis local truth

base: cd2bd419e1605633ff84c2e0e1e1b4a805b049f8; implementation: c2071d214ddb5c747ba264c70bc484d225c6692e; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/Infrastructure/Crisis/CrisisReporterImpl.php, modules/ai/AiCore/tests/Feature/Interactive/CrisisForkOrderTest.php, plans/2026.10.08-№2-EDUFY-HYBRID/grok/units.md
ledger: CrisisForkOrder moved only by probe --apply, actual4 cases. Pending32={'ai': 18, 'commerce': 6, 'school': 1, 'root': 7}. Original delivery obligation remains in pending CrisisContour/root tests and explicit CRISIS split, not forwarded or passed by a local outbox. Shared carrier scope prerequisite recorded before receipt integration.

Crisis fork4 native committed cases promoted; false parent-notified stamp removed. Delivery receipt remains mandatory; pending32 remain.

local: CrisisFork::release, CrisisReporterImpl::report, OutputSafetyFilter::screen and CrisisSlaMetrics::alertIfBreached preflight: no OFF owner flags/no foreign tables; no capability changed. Probe without apply reproduced fake ack: runner_exit1,283passed/1failed/1161assertions. First fixed probe retained pending due wrong test carrier school_id column: runner_exit1,283passed/1error. Corrected technical query to event type+payload.crisis_event_id after inspecting migrations. Final php tools/bin/probe C4.2 ai --only=Interactive/CrisisForkOrderTest.php --apply:exit0,runner_exit0,284passed/1162assertions/0skipped/18deferred. Native callback asserts SQL transactionLevel0; committed trait reused with explicit ServiceTestCase.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Infrastructure/Crisis/CrisisReporterImpl.php modules/ai/AiCore/tests/Feature/Interactive/CrisisForkOrderTest.php`: exit0, 0.2s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 78.48s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=284, passed=284, failed=0, errors=0, skipped=0, deferred=18
ai/AiCore/integration: tests=284, passed=284, failed=0, errors=0, skipped=0, deferred=18
failures: Actual reporter stamped parent_notified_at immediately after enqueue; new native assertion reproduced false ack (283green/1red). Removed the timestamp assignment, preserving fail-closed existing SLA behavior. A new test mistakenly assumed carrier school_id; corrected to real typed event/reference fields, no guard weakened. Fixed three stale ConsentScope::SchoolRef references and retired foreign ParentLink/grant/revoke fixtures via the existing world. Shared outbox→relay scope loss found by source inspection is an explicit next prerequisite, not silently ignored.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
