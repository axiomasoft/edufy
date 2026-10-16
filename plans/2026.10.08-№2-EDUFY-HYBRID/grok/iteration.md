# C4.2 — DEBT-ai unused Commerce surface

base: f0ea81448b75c6d94bf7422d68a6f0882c676c40; implementation: d52153317bca6af2788b6bf32a323b37b17647ce; status: in_progress (item).
paths: apps/ai/service.json, architecture/ledger/hybrid-progress.json, contracts/commerce/http/v1/operations.json, modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedger.php, modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedgerQuery.php, modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedger.php, modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php
ledger: Nine by_operation entries removed; eight unused wire consumes and matching AI consumer metadata retired; 54 current AI-Commerce link lists narrowed. Owner schemas/operation IDs unchanged; historical A1 source ledgers untouched. No test promoted.

Nine unused Commerce methods retired from two AI ports; actual repair/report calls remain separate. Pending38 unchanged.

local: Exact production-call audit on 309 AI source files: 9 method names, 0 invocations. AST edits required exact method sets in both ports and both unavailable adapters. No extra test for unused interface removal; gate runs existing native AI suites and binding/static checks. Pre-gate contracts check exit0,221operations/14owners/47events/0errors.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedger.php modules/ai/AiCore/src/Application/Ports/Commerce/CreditLedgerQuery.php modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedger.php modules/ai/AiCore/src/Infrastructure/Unavailable/CommerceCreditLedgerQuery.php`: exit0, 0.15s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.12s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 125.33s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=247, passed=247, failed=0, errors=0, skipped=0, deferred=23
ai/AiCore/integration: tests=247, passed=247, failed=0, errors=0, skipped=0, deferred=23
failures: No test/gate failure. Changed-line preflight caught whole-row formatting churn in owner operation metadata (836 changed lines); replaced only eight ports array spans with semantic equality against the draft, reducing diff to80lines before gate (rule47). No schema shape change/compat run needed.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
