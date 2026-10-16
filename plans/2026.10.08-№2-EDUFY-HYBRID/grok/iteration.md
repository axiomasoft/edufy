# C4.2 — current personal output facts до settlement locks, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

AiTaskRunWriter пишет personal lesson_summary/recommendations output через exact current PersonalArtifactWriter operation. SettleRunExecution авторизует локальную финализацию после capture вне SQL locks и повторно проверяет весь settlement state под lock. Unknown/rejected/current revoke не запускают owner IO под SQL. Confirmed capture сохраняется при отказе записи; bounded local recovery не release/recapture. Backoff/operator rows не получают новый grant. Удалён ставший лишним Deptrac exception. Предыдущий session custody commit3cd14f01 опубликован, SHA проверен. Исправлена запись предыдущего DB scope: фактический g1244253981058 all-owner schema70/70, а не44/44.

Gate g1251314015395 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 389 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 389 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Implement native durable session worker admission and once-only finalization, preserve original lifecycle/billing assertions with real worker steps; continue pending21 and C4.3/C5.2/C6.1/C6.2. No D/self-acceptance.
Предел: Owner consent/erasure/Commerce/provider facts в этих tests — explicit component doubles. Не заявляется live wire или real LLM sandbox acceptance. Current grant — observed operation fact, не atomic co-commit/revocation с другим owner. Global Platform lifecycle remains unavailable by owner decision. Durable session worker/finalization и21pending ещё не закрыты; closing full not_run.
Results: grok/results/C4.2-personal-settlement-before-lock.json.


Failures and resolutions:

- The RED test reproduced the existing remote erasure read under SQL. First green fixture used unscoped AiRunExecution.refresh and omitted ConsentService.isGranted expectation; canonical TenantSqlGuard and Mockery refused. Corrected explicit school query and explicit current fact double; final whole RunIntent70/70. No guards or grants weakened.
- Initial runner Pint refused the new test style before executing tests; formatted targeted file and reran.
- Previous unit narrative had copied an old44 DB count. Actual db.log proves all-owner70/70 due ownership manifest impact; result corrected from retained evidence.
