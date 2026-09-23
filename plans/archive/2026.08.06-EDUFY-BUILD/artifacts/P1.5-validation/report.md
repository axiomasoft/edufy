# P1.5 — GREEN

Реализованы конверт UUIDv7/actor/tenant/schema, реестр деклараций, атомарный producer+outbox, bounded SKIP LOCKED relay, очередь на каждого подписчика, retry/backoff и DLQ в статусе dead, атомарный inbox claim+DB effect, replay/ack/alert и scheduler. CoreX не добавлен (D202).

- Events: 21 tests / 111 assertions GREEN, включая реальные параллельные PG-соединения (конфликт unique inbox и пропуск заблокированной outbox строки), два независимых подписчика, rollback claim/effect, crash до ack, stale token fencing, PII masking payload/log/job, Cancellable вне outbox, история реестра из Git и покрытие всех DomainEvent в Modules/*/src.
- Negative stdout: `NEGATIVE RELAY: broken first handler → pending attempts=1, claim/effect rollback, second delivered → dead attempts=2; retained payload; no endless retry`.
- Arch: 5 tests / 170 assertions GREEN. Deptrac: 0 violations / 0 uncovered. Scoped PHPStan max: No errors. Pint: 34 files отформатированы.
- PG DDL: apply → rollback двух собственных миграций → pretend с SQL → apply. Test DB isolation preflight: DB_OK, `_test`. Relay дважды: `Outbox claimed: 0`; schedule:list: `* * * * * php artisan relay:sweep`.
- Python: phase=P1, events=0, handlers=0; реестр готов, событий волн пока нет.
- Carry-forward: GREEN; MISSING=0 (CHANGED/MOVED — существующее состояние канона).
- Независимое ревью: три Major исправлены (единый schema masking, SQL-guard граница перед subscriber, Git-history gate до/после коммита). Оставшихся замечаний нет. Проверен и задокументирован afterCommit failure: DB эффект не повторяется; внешний эффект требует durable intent в той же DB транзакции.

Поддерживающие файлы сверх списка шаблонов item: EventEnvelopeData (без ORM в Contracts), DomainEventDeliveryJob, registry integrity/concurrency worker и минимальная правка TenantSqlGuard (разрешает платформенный relay, закрывает обход в подписчике). Поведение соответствует Scope Included; предметных событий и новых платформенных сущностей нет.

FK users/org_schools ждут P2.2. Inbox удерживается без GC, delivered/dead сохраняются; это безопасно для дедупликации, retention обслужит будущий владелец. Defaults relay действуют до полного seed P1.6; при наличии definitions читается SettingsPort. afterCommit не несёт сообщение: durable outbox + scheduler переживают отсутствие callback.

Коммит ограничен собственными product/artifact/handoff и journal/state/status delta. В индекс помещаются journal/state/status, вычисленные только из HEAD + двух записей этого run: прежние чужие изменения общего журнала/проекций остаются в рабочем дереве. Живые виды регенерированы по полному текущему журналу; разница lineage остаётся dirty вместе с прежней работой. Foreign baseline (tooling/skills/config/plans/P1.3 и projection repair P1.4) не присваивается этому заданию.

write-site: pre_mutation: allow · pre_final: allow
Next: P1.6, implementation/medium, plan-exec; continuity reducer: continue-root.
