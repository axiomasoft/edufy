# Platform policy intent foundation

This is an internal, disconnected owner primitive. It does not complete P4.6,
certify a tenant census, authorize deletion, expose an HTTP operation, change a
consumer binding, or retire a lifecycle runner. The synchronous callback guard
remains separate.

`PolicyDestructiveIntents::acquire` accepts a stable operation UUID, an exact
retention-days key and an immutable batch SHA-256 digest in an explicit school
tenant context. One record covers one school and one policy, including its
minimum definition. It captures the authoritative positive days, verified
Platform-stored school/region/country chain and at most 32 exact guards. External
parent callbacks and other scope types are refused because their writers cannot
be frozen here. There is no cross-service database access or tenant SQL bypass.

The existing `settings-catalog` transaction advisory lock serializes acquisition,
completion and policy writes. New statement triggers bring Platform's scope
metadata and stored ancestry writes into that order. Row triggers refuse matching
value writes (including absent overrides), definition/catalog changes, scope
metadata changes and ancestry changes, checking both old and new identities.
Direct owner SQL follows the same rules as SettingsPort and catalog sync. A
truncate cannot preserve an exact subset and is refused while any intent is
in flight. Unrelated school overrides and unrelated policy keys remain writable.

Acquisition and completion reject outer transactions, try the catalog lock
without waiting, and limit transaction-local lock/statement waits to one/three
seconds. Acquisition permits at most 16 unresolved records per school; retries
of existing identities work at capacity. Terminal identities are retained for
deduplication. No history pruning or expiry-based release exists. The guard uses
fresh PostgreSQL VOLATILE function reads after the statement lock; writers in
repeatable-read or serializable isolation are refused, because their old snapshot
could otherwise miss a committed intent. Read-only transactions are unaffected.

An acquire retry returns the original record, even if terminal, and refuses a
different key or batch digest. A changed tenant cannot retrieve or complete that
record. `in_flight` means execution might have happened: lost responses, provider
exceptions, crashes, dead database sessions and elapsed time do not clear it.
`complete` requires the same school, operation and batch, an explicit `completed`
or `not_executed` outcome and the digest of an owner-held durable receipt. Its
exact retry is idempotent; conflicting receipts/outcomes are refused. Database
custody triggers prevent rewriting the binding/snapshot/guards, deleting the
identity, or reactivating a terminal operation. Migration rollback refuses a
nonempty custody table. The test harness alone clears its disposable records as
schema owner before Laravel's migration rollback.

The receipt digest is an attestation interface, not provider verification. There
is deliberately no route, scheduler, automatic release, recovery worker or caller
that uses this primitive to delete anything. Before wiring it, the owners still
need an owner-certified complete tenant census bound to the immutable provider
batch, exclusion of tenant/data/ancestry changes outside Platform, provider
recovery or fencing of requests already in flight, receipt custody and verification,
and tests at the actual DDL/byte-deletion boundary. A future owner must distinguish
terminal retries from permission to start new work; this record grants none.

## Focused proof

The new owner test class covers exact retries, identity conflicts, explicit
completion, absent overrides, territorial floors, catalog sync, old/new scope
movement, direct SQL, independent tenant/policy writes, a SQL statement waiting
across intent commit, a competing uncommitted owner writer, lost acquire and
completion responses, actual PostgreSQL backend termination/reconnection,
elapsed time, stale isolation, immutable custody, outer-transaction/external-parent
refusal, overlapping intents, bounded outstanding work, NULL school binding
rejection and rollback refusal for both unresolved and terminal custody.
