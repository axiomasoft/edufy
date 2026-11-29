# Event delivery

An owner publishes a committed business fact for independent consumers. For example, School publishes `analytics.school_facts.published` for Government's school-fact projection. The wire description lives in `contracts/school/events/analytics.school_facts.published/v1.schema.json`. Consumers declare the event in `apps/<service>/service.json`.

## From transaction to consumer

1. The owner records the business change and its outbox entry in the same local transaction. The outbox retains the explicit originating scope for relay. Transactional audit uses the owner-local audit carrier.
2. After commit, the relay publishes through the functions in the PostgreSQL `integration` schema. The publication catalog associates producer, event name and version with recipient keys.
3. A consumer claims a delivery. The consumer checks the lease when applying the effect. An expired lease fences the old worker out.
4. The fenced transaction checks the event version, aggregate revision and consumer inbox. It commits the local effect, inbox record and delivery acknowledgment together. Work that requires external I/O can create a durable local intent for separate execution.

## School creation audit

When School commissions a school, it commits the school record, its local audit and the v1 `schoolorg.school.creation_audited` outbox event together. The event identifies the local audit row, the `admin.school.create` action and its region. The envelope identifies the school and acting user. PostgreSQL verifies School's producer identity on append.

Platform imports that event and subscribes as `platform.audit.project`. Its handler checks the version, acting user, school scope and payload before writing to `audit_projection`. A replay with the same event ID keeps one projection and advances the projection cursor only once. The School transaction can finish before Platform receives the event. [Commission the first administrator and school](../../operations/runbooks/bootstrap.md)

## Payload and identity

The E1 envelope carries event ID, name, version, producer, occurrence time, correlation and causation IDs, scope, aggregate identity and revision, and the typed payload. The owner schema describes the payload for a given version. The consumer handles the envelope with its own types. The exporter lists the channels and messages in each event owner's `asyncapi.generated.json`.

## Recovery behavior

A duplicate inbox key suppresses another local effect. The receiver releases a delivery with a revision gap for later processing, acknowledges a stale revision, and quarantines an unknown event version. Publishers with missing or unsupported originating scope retain the local record for diagnosis. A worker must preserve the original event ID and scope during recovery.

Recipient lists can be pinned for existing publications. Changing a service manifest alone does not rewrite historical deliveries. The narrowly scoped reconciliation command in `tools/bin/db` supports explicit recipient additions for selected School and Government events. Its dry run reports the current and missing recipients before any maintenance change. The detailed operating procedure lives in `packages/outbox/README.md`.
