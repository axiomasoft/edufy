# C4.2 — проверка owning session перед run admission, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

ResolveSubjectScope больше не принимает AI-owned ai_session как opaque foreign subject. Разрешает actual tenant-scoped AiSession, проверяет school/student и optional external-session correlation, выводит отсутствующий student из собственной записи. Публичный StartAgentRun отклоняет mismatch до Commerce reserve и создания task/intent. Кризисный live-контур 60f67443 запушен, remote SHA проверен.

Gate g1152153593254 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 358 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 358 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Stable run operation/request binding, durable session initiator/closure and finalize-once after known settlement/current consent, then remaining pending C4.2.
Предел: Это проверка owning subject, не доказательство actor authority или async closure. Durable initiating-actor custody, stable operation id и finalize-once ещё предстоят. Owner-deferred principal и отсутствующие real providers не изменены. Closing full не запускался.
Results: grok/results/C4.2-native-session-scope.json.


Failures and resolutions:
