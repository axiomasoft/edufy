# Bounded School registry capture

This I20 prerequisite supplies an internal SchoolOrg transactional mutation prefix
for `school.org_schools`. It grants no source completeness, historical reconstruction,
source session, report processing/disclosure rights or production activation.
Government's authority epoch and official publications are independent and unchanged.
Coverage/closure witnesses are not captured. Journal now contributes bounded
[attendance/mark invalidation](../../Journal/docs/reporting-capture.md) through
the same local reporting port, with Journal-owned registrations and custody.
Its separate [GIA extension](../../Journal/docs/gia-reporting-capture.md) adds
admission/result invalidation through the same committed prefix, with no personal
source versions, history or completeness witness.
The additive
[academic source-field extension](academic-structure-capture.md) shares this existing
epoch/cursor and ordinals, with its own minimal marker table and explicit exclusions.
The approved [local reporting port](reporting-capture-port.md) now also supports
Contingent's independently owned [enrollment invalidation](../../Contingent/docs/enrollment-capture.md),
without SchoolOrg writing Contingent rows or granting report authority.

`RegistryCapture::capture()` returns an epoch UUID and canonical decimal uint64 cursor.
It refuses provisional mutations in the caller's transaction. This is an observed
committed prefix, not a current-authority/publication fence. Both epoch and cursor
must match for equality; numbers from different epochs cannot be compared.

Installation locks schools and the network parent before creating epoch/cursor zero.
Existing schools receive no invented versions. Even an empty installation records
`historical_baseline=unknown` and `source_coverage=unknown`; onboarding dates, census
proofs and successful writes cannot change those values. There is no historical
roster/baseline witness or period closure here.

The exact durable marker allowlist is `epoch`, `cursor`, `ordinal`, `operation`,
`before_school_id`, `after_school_id`. These are institution identity and technical
invalidation metadata authorized by this bounded execution. INSERT carries only the
new ID, DELETE only the old ID, and UPDATE both, including primary-key corrections.
There is no FK back to live schools, so deletion preserves the invalidation marker.
No name, contact, settings, territory, ministry, activity, timezone, effective date,
human subject/actor, SQL text, credential, writer identity or observation timestamp
is persisted in the marker. UPDATE records invalidation even for a no-op value.
This is deliberately insufficient for reconstructing row values or existence bounds.
Sensitive source versions and their retention/subject mapping require the separate
I20 M8 owner input. No cleanup/erasure TTL or policy is introduced.

## Included writers and lock discipline

| Actual path | Coverage |
| --- | --- |
| `EnsureSchool::ensure`, including `school:onboard` | SQL INSERT after existing territory/creation checks; original audit, marker and counter share its transaction. Retry finding an existing school does not fabricate another insert. |
| `SchoolMinistryDenormEloquentWriter::applyJurisdiction`, direct application caller and `JurisdictionChangedConsumer` | Same conditional UPDATE; newer projection, marker and inbox rollback together. Ministry remains Government's projection. Empty stale UPDATE may advance cursor without a marker; duplicate inbox does no UPDATE. |
| Mutable `School`, query builder, direct runtime PDO | BEFORE statement fence and AFTER row marker cover every INSERT/UPDATE/DELETE independently of application hooks. |
| Multi-row/bulk SQL, CTE, UPSERT, COPY, ID replacement, DELETE | Every actual row effect gets an ordinal within the same transaction cursor. Failed constraints and savepoints roll back counter, markers and existing census changes. |
| `org_school_networks` DELETE → `org_schools.network_id ON DELETE SET NULL` | Network BEFORE DELETE locks the counter before any parent row; nested FK UPDATE uses the same cursor and writes child markers. The other outgoing School registry FK (`type_id`) is restrictive, and territory/ministry references have no cross-service FK. |

The production registry source/migration search identifies onboarding and the projection
writer, the unrestricted ORM carrier, runtime CRUD, and this network FK path. SQL
triggers cover subsequent DML callers of this same relation as well. They do not
assert a complete registration manifest for the broader School reporting source.

Order is capture counter → existing census generation → owning row mutations → local
audit/outbox. PostgreSQL's alphabetical BEFORE statement trigger order puts
`org_school_capture_begin` before `org_school_census_mutation`. A network DELETE also
takes the counter first. One transaction increments the counter once and numbers its
row effects with ordinals; empty statements/network deletes can conservatively advance
it. A competing writer waits until commit/rollback, so the counter is a committed
prefix, never sequence allocation or a timestamp. Numeric/ordinal exhaustion fails
closed. Explicit callers that prelock owning rows must follow the same order;
arbitrary reversed SQL can deadlock and must roll back/retry without bypassing capture.
No network/Files/Notifications IO is added to any lock or transaction.

## Custody and compatibility

The capture and custody triggers are ALWAYS enabled. Trigger-only definer functions
validate their relation/phase, use schema-qualified relations and `pg_catalog` search
path, and are aligned to the new relations' owner on reinstall. Immutable custody
guards reject direct INSERT/UPDATE/DELETE even after blanket runtime CRUD regrants;
runtime has no trigger/role/replication ownership. Normal TRUNCATE, including trusted
administrator TRUNCATE, is refused. The census regression therefore clears registry
rows through captured DELETE; census wire payloads and its separate grants stay intact.

Used custody refuses destructive downgrade. Trusted migrator/owner DDL is still an
administrative boundary: disabling capture/import/partial restore cannot be called
an intact old epoch. Compatible restore must preserve schools, epoch, counter, markers
and census together. Missing custody fails closed. There is no automatic gap repair,
reseed, restore procedure, event transport or production rollout in this prerequisite.

Verification uses `RegistryCaptureCutTest`, guarded PG16 `RegistryCaptureOwnerTest`
(real `school_runtime`, independent connections/processes), onboarding/projection and
schema/ancestry regressions, census wire, real Government→School delivery, and Analytics
`SourceCompletenessCheckpointTest`. Explicit authority/territory fixtures qualify
local mechanics only. Exact commands, results and candidate hashes belong in the
adjacent evidence directory; an unexecuted check is never a pass.
