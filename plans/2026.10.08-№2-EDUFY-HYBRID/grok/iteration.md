# C4.2 — U7b durable lifecycle

base: 3b601b93804f4ff634363a6e79fc39f94c00e914; implementation: 7eebf0b98396d6900af36c77751623a7cefcc047; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/Application/Run/ConfirmAgentRun.php, modules/ai/AiCore/tests/Feature/Lifecycle/AgentRunnerLifecycleTest.php, modules/ai/AiCore/tests/Feature/Lifecycle/AiTaskFsmTest.php, modules/ai/AiCore/tests/Feature/Lifecycle/AiTaskOutboxTest.php, modules/ai/AiCore/tests/Feature/Lifecycle/support.php, modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php, modules/ai/AiCore/tests/Support/CommittedRunDatabase.php, modules/ai/AiCore/tests/Support/LocalAuditRow.php
ledger: Three existing files promoted through probe with actual20/3/7 JUnit cases. Two support records cite actual consumer-suite counts; original49 persistence cases retained. Pending45=ai30/root8/commerce6/school1. Two native own caps reject/status and generated AI catalog staged with implementation; no foreign cap enabled.

FSM20/outbox3/runner7 promoted with explicit post-commit worker and native carriers; rejection checks initiator before no-op. Pending45 remain.

local: Preflight ExecuteRunExecution, ConfirmAgentRun, SweepStaleRuns, RejectAgentRun and AgentTaskReaderImpl::status paths; only own reject/status flags enabled. Probe FSM/outbox first0discovery (trait conflict; rejected), then205passed5errors807assertions (outbox3promoted); FSM fix210/210819assertions. Negative rejection-owner probe211passed1failed822assertions reproduced missing auth; fixed212/212825assertions (FSM20promoted). Runner probe218passed1error871assertions (status capability); after preflight activation219/219877assertions,0skip,30deferred (runner7promoted). Actual report confirms originalRunIntent49 unchanged passes.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Run/ConfirmAgentRun.php modules/ai/AiCore/tests/Feature/Lifecycle/AgentRunnerLifecycleTest.php modules/ai/AiCore/tests/Feature/Lifecycle/AiTaskFsmTest.php modules/ai/AiCore/tests/Feature/Lifecycle/AiTaskOutboxTest.php modules/ai/AiCore/tests/Feature/Lifecycle/support.php modules/ai/AiCore/tests/Feature/Run/RunIntentTest.php modules/ai/AiCore/tests/Support/CommittedRunDatabase.php modules/ai/AiCore/tests/Support/LocalAuditRow.php`: exit0, 0.66s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 65.4s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=219, passed=219, failed=0, errors=0, skipped=0, deferred=30
ai/AiCore/integration: tests=219, passed=219, failed=0, errors=0, skipped=0, deferred=30
failures: (1) Pest generated Feature RefreshDatabase collided with custom real-commit trait: explicit ServiceTestCase binding fixes it; zero discovery rejected. (2) New direct task.fail positive expectation was wrong: runner guard intentionally refuses it; test now proves refusal while unknown-provider behavior is covered separately. (3) Raw audit-carrier read blocked by TenantSqlGuard: own read-only test Eloquent view keeps normal tenant scope, no bypass/allowlist relaxation. (4) Missing own reject/status capabilities found; exact public entry preflights enabled two only. (5) Real rejection authorization gap reproduced by negative test: another actor could reject before/after idempotent terminal state. Shared initiator guard now runs before repeat return; revoked-consent owner rejection remains allowed.
not_run: Real provider/Commerce sandbox, live owner-chain commands, consent transport and OS SIGKILL remain unverified. All migrated lifecycle cases use original seeded free agents; original49 paid-intent protocol cases remain local evidence. Closing/full still awaits writable /workspace; mirror CI billing remains blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
