# C4.2 — локальный durable session close и инициатор, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

StartSession сохраняет initiator из trusted FSM argument. Public close/abort и FSM policies проверяют saved actor до active/idempotent terminal effects; payload actor не authority. Console expiry использует null actor. Close больше не вызывает генерацию, Commerce, output или profile под FSM lock: один operation/snapshot/end time атомарно со status. Fixed end time сохраняет media cost при recovery. Неизвестный legacy actor или unbound task остаются operator work. SQL защищает immutable actor/closure/request/task custody, unresolved deletion и used-schema rollback; новый actor проходит K1 без foreign FK. Предыдущая профильная единица a082c073 опубликована и SHA проверен.

Gate g1244253981058 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 387 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 387 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Repair task result consent/erasure reads under settlement locks, then durable session worker admission/finalize-once. Continue21pending and C4.3/C5.2/C6.1/C6.2; no D/self-acceptance.
Предел: Это локальная object/initiator binding, не end-user authentication и не deferred School/Content/Moderation principal protocol. Worker admission/finalization ещё не реализованы; исторические SessionLifecycle/SessionBilling и остальные21pending не закрыты. No global lifecycle or provider sandbox acceptance; closing full not_run.
Results: grok/results/C4.2-durable-session-close-intent.json.


Failures and resolutions:

- First preflight parser expected JSON-only output from --enable, but CLI appends status lines. Corrected to decode the leading JSON and reread the post-enable path before asserting all own flags ON; no additional capabilities enabled from failures. A shell without set-e briefly continued the first7case run after parser error; it passed, but authority was revalidated and actual runtime fixture rerun7/70 before gate.
- Attempted nonexistent tools/bin/test-ledger; corrected to canonical php tools/bin/test ledger before gate; zero violations.
