# C4.2 — durable run operation и immutable request binding, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

AgentRunRequest принимает optional native operationId и canonical immutable body fingerprint. Task хранит unique operation/hash pair, SQL не позволяет rebind; used binding блокирует rollback. Paid intent сохраняет тот же operation и fingerprint до reserve. Replays находят queued/terminal task; unknown reserve и lost admission commit ACK продолжают ту же работу. Interleaved callers сходятся на одной task/execution/intent; unkeyed request не присваивает identified active task. Legacy callers сохраняют nullable behavior. Function/trigger зарегистрированы у AiCore, без новых foreign grants или публичного API. Предыдущая native session scope единица6ee4d7a3 запушена, remote SHA проверен.

Gate g1212263686527 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 375 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 375 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Current consent authorization before local profile locks, then durable session initiator/closure and finalize-once after known settlement. Remaining21pending C4.2, no wave D.
Предел: Commerce/LLM в paid component tests остаются явными doubles; interleaved admission не заявляется как параллельный multi-connection load test. Physical unique/rebind checks выполнены под actual ai_runtime. Это prerequisite, не готовое async закрытие сессии. Initiating actor/closure custody и finalize-once ещё не реализованы. Owner-deferred principal, отсутствующие providers, closing full и green mirror CI не изменены.
Results: grok/results/C4.2-native-run-operation.json.


Failures and resolutions:

- First extended schema run1passed/72errors: migrate:fresh drops tables but leaves the helper function; CREATE OR REPLACE repaired the owning migration.
- Next72passed/1error: application named-edge guard refused the physical rebind-negative test before PostgreSQL. Test now uses the same guarded run PDO with explicit id/school predicate, without disabling the application guard; actual ai_runtime uniqueness/immutability proof6/6 followed.
- First gate g1208093654623 passed AI375/375 but DB42passed/2failed from one V1: ai.guard_ai_task_operation_identity() was not in data-ownership.json. Registered exact private function/trigger and regenerated the AI catalog with complete semantic equality; final DB44/44.
