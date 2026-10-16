# C4.2 — U7b voice fixture

base: 75a76ecdaf132d2720fe52fd6cbd2797cb1fb1e2; implementation: f15df1538771abb3d7a66b42f76cddf891e3a8f7; status: in_progress (item).
paths: architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, modules/ai/AiCore/tests/Feature/Voice/DictationFlowTest.php, modules/ai/AiCore/tests/Feature/Voice/DisclosureCadenceTest.php, modules/ai/AiCore/tests/Support/voice-fixtures.php
ledger: DisclosureCadence moved only via probe --apply actual1case. Root no-assertion support helper (pending:C4.3) replaced_by owning support, whose record explicitly cites actual consumer1case. C4.3 pending46->45 from helper disposition; no system acceptance promoted. C4.2 pending48=ai33/root8/commerce6/school1.

Voice helper uses native opaque refs and existing owner doubles; disclosure cadence promoted1case. Dictation durable/Journal migration remains separate; pending48.

local: capabilities path ai StartSession::execute, StartSession::createFromTransition and ConfirmDictation::execute ->exit0; all reached native owner guards already available, no new cap. php tools/bin/probe C4.2 ai --only=Voice/DisclosureCadenceTest.php --apply ->exit0,189passed,747assertions,0skipped; actual cadence1case. Default/current owner facts supplied through existing InteractiveWorld; no foreign ORM.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/tests/Feature/Voice/DictationFlowTest.php modules/ai/AiCore/tests/Feature/Voice/DisclosureCadenceTest.php modules/ai/AiCore/tests/Support/voice-fixtures.php`: exit0, 0.2s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.17s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 55.75s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=189, passed=189, failed=0, errors=0, skipped=0, deferred=33
ai/AiCore/integration: tests=189, passed=189, failed=0, errors=0, skipped=0, deferred=33
failures: none; actual disclosure case passed on first probe. Dictation has known legacy synchronous/Journal expectations and was not probed or promoted in this unit.
not_run: DictationFlow business scenarios, real Voice/LLM/Commerce providers, live cross-owner commands and OS SIGKILL not certified. Closing/full still awaits writable /workspace; mirror CI billing blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
