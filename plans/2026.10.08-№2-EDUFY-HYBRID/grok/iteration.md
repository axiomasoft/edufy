# B1.1 — transport schema и owner-local carriers

base: 7ce656cfa4b24787ffee8e80f67c6b3cc15a685f (batch-2 cleanup)  status: ready_for_review  result: `results/B1.1.json`
owner: GO for wave B (Дмитрий, 2026-10-10); stop after B1.1 — B1.2 not started.

Сделано: `packages/outbox` (edufy/outbox) — owner-local outbox/inbox/audit (+партиции) в каждой owner schema, relay
(idempotent append → CAS mark → local delivery → ack), afterCommit wake-up + `outbox:relay` каждую минуту; technical
schema `integration` (versioned catalog, narrow SECURITY DEFINER append/claim/ack/retry, publish/backfill/tombstone только
platform_maintenance); runtime `Unavailable*` заглушки удалены, Platform bindings сняты; admin BFF (без schema) —
named fail-closed `SchemalessAuditPort`; 14 owner apps подключают OutboxServiceProvider; TableOwnership (baseline 19,
shrink-only) + ci-negatives B6; контракт aicore.task.completed; ledger pending:B1.1 = 0.

Проверки (локально): container sweep 15/15 binding 0; service suites 15/15 (108 suites, passed 69, no-tests 33, skeleton 6,
failed 0; tenant-guard negative в каждом component suite); package unit kernel 19, runtime 18, testing 11, outbox 6;
pgsql runtime 9, testing 1, outbox 8; db-clean-install 43/0 (transport-flow 27/0, matrix 970/0); ci-negatives 47/0;
contracts-negatives 20/0; contracts check 0 errors; workspace/manifest OK; ledger 0 violations; test-runner 20/0;
module-independence 42/0; pint OK. Image roles с БД под runtime LOGIN и QUEUE_CONNECTION=database: school (полный путь до
integration.int_events), ai/commerce/community (worker берёт RelayOutboxJob, outbox delivered); остальные 10 — не
запущены: диск общего бокса 100%.

Вопросы и предложения: `wave-B-proposals.md` (17 по B1.1 + 26 по B1.2–D4.1).
