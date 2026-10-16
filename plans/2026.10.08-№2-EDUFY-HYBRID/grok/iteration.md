# C4.2 — U7b dictation

base: ee07ae3fd01840fadcdba6e173db4220269ba740; implementation: 59618109181d3a89f571fc44fd180ed3b37350df; status: in_progress (item).
paths: apps/ai/bootstrap/catalog/capabilities.json, architecture/ledger/hybrid-progress.json, architecture/ledger/table-ownership-baseline.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json, modules/ai/AiCore/CONTEXT.md, modules/ai/AiCore/src/Application/Dictation/StartDictation.php, modules/ai/AiCore/tests/Feature/Voice/DictationFlowTest.php
ledger: DictationFlow moved by probe --apply actual7 JUnit cases, no skipped. Retired its exact bil_credit_entries foreign-SQL baseline pin. Own StartDictation capability and generated AI catalog staged with implementation. Pending44=ai29/root8/commerce6/school1; no cross-service live acceptance or new product route.

Dictation7 native cases promoted: explicit worker, AI-only reports, disabled/cross-student admission closes before provider IO. Pending44 remain.

local: Preflight StartDictation, RouteDictationDraft, ConfirmDictation confirm/reject; exact native start flag activated. Probe#1 ->220passed5failed (1assert/4errors),881assertions: known OFF flag and cross-student voice IO bug reproduced. Probe#2 ->222passed4errors886assertions: guards passed, missing Commerce entitlement double. Existing seedAiDurableLifecycle reused; probe#3 ->226/226920assertions,0skipped,29deferred; actual7promoted. Strict preflight-ready helper exits on OFF/native zero-method reports before test. static-arch ->exit0,22rules0failed0errors.
checks:
- `tools/vendor/bin/pint modules/ai/AiCore/src/Application/Dictation/StartDictation.php modules/ai/AiCore/tests/Feature/Voice/DictationFlowTest.php`: exit0, 0.19s.
- `php tools/bin/contracts check`: exit0, 0.19s.
- `php tools/bin/test ledger`: exit0, 0.02s.
- `../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress`: exit0, 2.21s.
- `bash tools/bin/gate --only=ai --suites`: exit0, 65.53s.
service-suites ai: 6 suites, passed 6, no-tests 0, skeleton 0 (neither counted as passed), failed 0
ai/AiCore/unit: tests=12, passed=12, failed=0, errors=0, skipped=0, deferred=0
ai/AiCore/application: tests=226, passed=226, failed=0, errors=0, skipped=0, deferred=29
ai/AiCore/integration: tests=226, passed=226, failed=0, errors=0, skipped=0, deferred=29
failures: Initial local test launch wrongly continued after printed owner OFF preflight; strict executable checker plus rule62 now blocks that. Existing StartDictation opened voice before both capability admission and checking that student owns the native session: negative test reproduced unexpected provider call. Admission now runs first and native session/student match precedes IO; regression covers disabled cap zero SQL/IO and another enrolled/consented student. Next four errors were missing Commerce entitlement fixture; reuse existing durable lifecycle seed supplies named owner facts. All guards retained; foreign SQL pin shrunk.
not_run: No real Voice/LLM/Commerce provider, live Journal/Social command, consent-event transport or OS SIGKILL proof. Dictation uses original zero-price seeded agents; paid protocol cases remain separate. Closing/full still awaits writable /workspace; mirror CI billing blocked.
rollback: revert this unit; keep durable pending work and compatible decoders.
