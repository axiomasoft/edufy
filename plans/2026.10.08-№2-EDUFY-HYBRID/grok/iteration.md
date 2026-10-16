# C4.2 — U7b production provider boundary

base: a80b0443151dcf14ab9876f9e0b636e00cb413c6; implementation: 1d726c425c784e9a8a09bfac2af048b0f2cf6b33; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/Infrastructure/Compliance/RecordingInteractiveTransfer.php, modules/ai/AiCore/src/Infrastructure/Composition/FakeProviderGuard.php, modules/ai/AiCore/src/Infrastructure/Llm/FakeLlmDriver.php, modules/ai/AiCore/src/Infrastructure/Voice/FakeVoiceSessionDriver.php, modules/ai/AiCore/src/Infrastructure/Voice/VoiceDriverManager.php, modules/ai/AiCore/tests/Feature/Run/ProviderAvailabilityTest.php
ledger: New regression target actual canonical runner counts; no existing pending test forwarded/promoted. Same root cause across provider fixtures uses one module-local guard. Existing provider absence remains unavailable per owner; no real-provider PASS.

Production fake LLM/voice/recording refuse before fake effects; native7 cases preserve local fixtures. Pending35 unchanged.

local: php tools/bin/test ai ProviderAvailabilityTest: intentional reproduction exit1,4failed/3passed/8assertions; fixed exit0,7passed/22assertions/0skipped/21deferred. Fresh direct/manager capability reports + strict checker (no owner flags enabled): [{"entry":"FakeLlmDriver::complete","methods":4,"off_owner_flags":[]},{"entry":"FakeVoiceSessionDriver::open","methods":2,"off_owner_flags":[]},{"entry":"FakeVoiceSessionDriver::close","methods":2,"off_owner_flags":[]},{"entry":"FakeVoiceSessionDriver::onTranscript","methods":2,"off_owner_flags":[]},{"entry":"FakeVoiceSessionDriver::emitFinalTranscript","methods":2,"off_owner_flags":[]},{"entry":"VoiceDriverManager::open","methods":12,"off_owner_flags":[]},{"entry":"RecordingInteractiveTransfer::invoke","methods":2,"off_owner_flags":[]},{"entry":"LlmDriverManager::complete","methods":5,"off_owner_flags":[]}]. Direct fake entry paths preflighted before reproduction; explicit LLM-manager report added after source inspection, confirming no native owner flag/foreign IO in that dispatcher.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Infrastructure/Compliance/RecordingInteractiveTransfer.php modules/ai/AiCore/src/Infrastructure/Composition/FakeProviderGuard.php modules/ai/AiCore/src/Infrastructure/Llm/FakeLlmDriver.php modules/ai/AiCore/src/Infrastructure/Voice/FakeVoiceSessionDriver.php modules/ai/AiCore/src/Infrastructure/Voice/VoiceDriverManager.php modules/ai/AiCore/tests/Feature/Run/ProviderAvailabilityTest.php`: exit0, 0.19s.
- `php tools/bin/contracts check`: exit0, 0.18s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.16s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 75.56s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=266, passed=266, failed=0, errors=0, skipped=0, deferred=21
ai/AiCore/integration: tests=266, passed=266, failed=0, errors=0, skipped=0, deferred=21
failures: Intentional new negatives exposed actual production fixture success: LLM/voice/recording did not throw; voice manager reached Identity before rejecting fake selection. Shared production fence plus facade pre-consent fence fixes this. Red4/green7 actual runner facts retained. New guard rejects before text/callback/recording effects; no safety gate weakened.
not_run: Live transport/provider, OS SIGKILL, whole-item closing/full; absent products remain explicit unavailable per owner scope.
rollback: revert this unit; keep durable pending work and compatible decoders.
