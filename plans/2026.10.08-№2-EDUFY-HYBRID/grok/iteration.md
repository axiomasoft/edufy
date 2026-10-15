# C4.2 — DEBT-ai B2c-history

base: a5f1bdc619e1ea9acfaa6750f93ddcaecb9ab1d7; implementation: 04cd07b2fe390383dbe0821a135c2a704981fa97; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, architecture/ledger/closed-iteration-debt.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/AiCoreServiceProvider.php, modules/ai/AiCore/src/Application/Ports/Identity/ConsentHistory.php, modules/ai/AiCore/src/Application/Profile/ConsentExclusionReview.php, modules/ai/AiCore/src/Application/Profile/SerializePersonalArtifacts.php, modules/ai/AiCore/src/Application/Run/AiTaskRunWriter.php, modules/ai/AiCore/src/Contracts/PersonalArtifactLock.php, modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpConsentHistory.php, modules/ai/AiCore/src/Infrastructure/Lifecycle/GuardsPersonalArtifactWrites.php, modules/ai/AiCore/src/Infrastructure/Persistence/KnowledgeMapStoreRepository.php, modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityConsentHistory.php, modules/ai/AiCore/tests/Feature/PersonalData/PersonalArtifactBoundaryTest.php, modules/ai/AiCore/tests/Feature/Run/ConsentHistoryClientTest.php, modules/ai/AiCore/tests/Support/ErasureRequests.php, tools/deptrac/baseline.yaml
ledger: Retired revocations/synchronized debt; current History links reflect local callbacks versus wire facts. Two new test rows have actual runner counts (7+5). No pending test promoted.

Identity revocation history is a wire read; AI artifact callbacks/transactions stay local and recheck current consent. Six B2 entries remain.

local: php tools/bin/test ai ConsentHistoryClientTest|PersonalArtifactBoundaryTest -> exit0,12 passed,23 assertions,0 skipped,37 deferred; Identity history binding/empty/error/reference checks and real AI aggregate rollback/current revoke/erasure cases. After layer correction, php tools/bin/test ai PersonalArtifactBoundaryTest ->exit0,5passed/12assertions/0skip; unchanged history cases were not rerun locally.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/AiCoreServiceProvider.php modules/ai/AiCore/src/Application/Ports/Identity/ConsentHistory.php modules/ai/AiCore/src/Application/Profile/ConsentExclusionReview.php modules/ai/AiCore/src/Application/Profile/SerializePersonalArtifacts.php modules/ai/AiCore/src/Application/Run/AiTaskRunWriter.php modules/ai/AiCore/src/Contracts/PersonalArtifactLock.php modules/ai/AiCore/src/Infrastructure/Clients/Identity/HttpConsentHistory.php modules/ai/AiCore/src/Infrastructure/Lifecycle/GuardsPersonalArtifactWrites.php modules/ai/AiCore/src/Infrastructure/Persistence/KnowledgeMapStoreRepository.php modules/ai/AiCore/src/Infrastructure/Unavailable/IdentityConsentHistory.php modules/ai/AiCore/tests/Feature/PersonalData/PersonalArtifactBoundaryTest.php modules/ai/AiCore/tests/Feature/Run/ConsentHistoryClientTest.php modules/ai/AiCore/tests/Support/ErasureRequests.php`: exit0, 0.62s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 0.55s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 89.19s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=126, passed=126, failed=0, errors=0, skipped=0, deferred=37
ai/AiCore/integration: tests=126, passed=126, failed=0, errors=0, skipped=0, deferred=37
failures: First Deptrac preflight exit1: three new Domain-to-Application dependencies propagated through the model trait, plus three unmatched old baseline pairs. Fixed with native AI PersonalArtifactLock Contract and Application implementation binding; removed only three obsolete baseline entries, no new waiver. Five affected artifact tests rerun: exit0,5passed/12assertions; seven unchanged history cases retain their green local evidence. Rule41 records the layer boundary.
not_run: Live owner transport/provider, OS SIGKILL, global cross-owner serialization (not promised), whole-item closing/full. Missing /workspace parent was requested from owner; absent products stay explicit unavailable.
rollback: revert this unit; keep durable pending work and compatible decoders.
