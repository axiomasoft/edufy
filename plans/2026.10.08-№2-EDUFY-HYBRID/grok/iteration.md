# C4.2 — DEBT-ai entitlement

base: 9093bb0c8fd3b32b897c260603ab8f73d9dfcddd; implementation: 60159556e3ead9118249fa959185db583c513e30; status: in_progress (item).
paths: apps/ai/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, contracts/commerce/http/v1/operations.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Commerce/EntitlementPort.php, modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpAgentEntitlements.php, modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceEntitlementPort.php, modules/ai/AiCore/tests/Feature/Run/AgentEntitlementsClientTest.php, modules/ai/AiCore/tests/Support/CommerceEntitlements.php, plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md, tools/tests/contracts-negatives.sh
ledger: New actual8-pass test row; unused creditGrant removed from AI port, app consumes and owner metadata; current links narrowed. Pending:C4.2 remains57.

Current Commerce entitlement is wired before run admission; unanswered facts block without task/intent. Unused grant query retired.

local: php tools/bin/capabilities path ai StartAgentRun::run --json ->exit0. php tools/bin/test ai AgentEntitlementsClientTest ->exit1 (6passed,2errors,15assertions); explicit tenant predicate fixed. Repeat ->exit0,8passed,17assertions,0skipped.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Commerce/EntitlementPort.php modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpAgentEntitlements.php modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceEntitlementPort.php modules/ai/AiCore/tests/Feature/Run/AgentEntitlementsClientTest.php modules/ai/AiCore/tests/Support/CommerceEntitlements.php`: exit0, 0.12s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.15s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 92.45s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=161, passed=161, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=161, passed=161, failed=0, errors=0, skipped=0, deferred=37
failures: Two test errors: unscoped AiRunIntent count triggered TenantSqlGuard. Qualified school predicate added; guard unchanged. Rule50 requires explicit scope for durable models. First gate g0323261341960 failed negatives: stale exact pending:C4.2 substitution made no mutation after configured fallback changed. Fixture now injects closed pending:C4.1 regardless current reason and requires exactly one replacement. bash tools/tests/contracts-negatives.sh ->exit0,22pass0fail.
not_run: No actual Commerce/LLM sandbox exists; no live-owner acceptance. Legacy automatic monetary repair remains unavailable pending owner decision; full gate awaits writable /workspace; mirror CI billing remains blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
