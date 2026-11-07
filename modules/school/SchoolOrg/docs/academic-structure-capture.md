# Bounded academic structure invalidation

This I20 prerequisite extends the existing SchoolOrg registry epoch/cursor with
selected SchoolOrg academic source mutations. It creates no second epoch, counter,
public protocol, role, report admission or production activation. Government's
independent authority cut and publication custody remain separate.

## Exact registration

| Relation | Included mutations |
| --- | --- |
| `org_academic_years` | Every INSERT/DELETE; UPDATE naming `id`, `school_id`, `name`, `starts_on` or `ends_on`. |
| `org_classes` | Every INSERT/DELETE; UPDATE naming `id`, `school_id`, `academic_year_id` or `grade`, including nullable grade. |

These are the academic source fields in Government Source Coverage Design §3.1,
plus identities and school ownership needed for invalidation. All included UPDATEs
invalidate even when the value is unchanged; an empty statement/UPSERT can advance
the counter without a row marker. Multi-school ownership corrections invalidate
both old and new schools. A school/class/year FK failure rolls everything back.

The actual production surfaces are mutable `AcademicYear`/`SchoolClass`, tenant
Eloquent/query builders and blanket local runtime CRUD. No dedicated academic
mutation command was found in owning source. SQL statement/row triggers also cover
raw PDO, CTE, multi-row SQL, COPY, UPSERT, ID correction and deletion; future DML
callers of these same registered fields inherit them. There is no broader School
source registration/completeness claim.

UPDATEs naming only year `is_current`/timestamps or class `name`, `is_active`,
`room_id`, `homeroom_staff_id`/timestamps are explicitly excluded. Combined updates
that also name an included field are captured once per row. In particular,
room DELETE → class `room_id SET NULL` and Contingent staff DELETE → class
`homeroom_staff_id SET NULL` change no registered academic source field. Column
specific statement and row triggers do not acquire the counter for those effects.
This academic migration installs no trigger, grant or policy on a Contingent relation.
The separate approved [local reporting port](reporting-capture-port.md) and
[enrollment extension](../../Contingent/docs/enrollment-capture.md) now reuse the
same counter through their owning contracts. Existing FK
policies and consumers of these additional fields retain their own semantics;
this limited cursor is not their revision or a complete context revision.

## Minimal durable custody

`org_structure_capture_changes` has exactly `epoch`, `cursor`, `ordinal`, `dataset`,
`operation`, `before_school_id`, `after_school_id`. Dataset is `academic_year` or
`class`; operation is INSERT/UPDATE/DELETE. The IDs identify institutions only.
Whole-school invalidation needs no class/year identities or academic values.
There are no human references, room/staff IDs, actor, name, dates, SQL text,
credential, writer identity or observation timestamp. No live-row FK erases markers.
The existing six-column registry marker table is unchanged.

The existing singleton counter serializes registry and these academic mutations:
one cursor per transaction, one shared ordinal sequence across both marker tables.
Order remains counter → existing registry census lock when applicable → owning rows
→ local audit/outbox. A pending writer cannot be overtaken. No HTTP, Files or
Notifications IO is added. Explicit SQL callers prelocking rows must follow this
order; arbitrary reversed transactions retain ordinary PostgreSQL rollback/retry
requirements. Excluded FK reference-only mutations cannot acquire the counter
after a parent lock. They are tested with real parents and an independently held
counter, rather than treated as source writers or hidden capture gaps.

ALWAYS triggers and trigger-only, schema-qualified definer functions with
`pg_catalog` search path preserve custody after blanket runtime CRUD regrants.
New relations/functions align with the existing counter owner. Runtime cannot
forge/rewrite/delete markers, disable triggers or use replication/owner privileges.
Normal TRUNCATE is refused even for an administrator. Used academic custody refuses
destructive downgrade. A downgrade of the original registry primitive requires
removing dependent academic capture first through the migration order.

Installation locks the existing counter before academic relations and preserves
all prior registry cuts and markers. Existing academic rows receive no backfill.
The original epoch's start is **not** an academic capture-start witness. Historical
baseline and source coverage remain `unknown`, including on empty installation.
No opening witness, historical values, period closure, principal authority,
sensitive retention policy, Contingent/Journal capture, publication, or parent I20
completion follows. Compatible restore must preserve registry and academic data,
counter and both marker tables together; lost custody fails closed. Trusted
migrator/owner DDL remains an administrative boundary, not an automatic gap repair.

## Verification selection

Before discovery the new owner test is registered in the active test ledger and
`tests/owner-boundaries.json`. `AcademicStructureCaptureOwnerTest` uses PG16,
actual `school_runtime` LOGINs and independent processes. Its negative cases cover
raw DML capture, rollback/savepoints, constraints, provisional cuts, shared cursor
and ordinals, no-overtaking, pre-row locking, real excluded FK effects, runtime
custody, TRUNCATE, invalid trigger registration, exhaustion and legacy upgrade.

Affected regressions are `RegistryCaptureCutTest`, `RegistryCaptureOwnerTest`,
`SchoolOrgSchemaTest`, `RawSchoolSqlGuardTest`, `StructureWireTest`,
`ClassTermContextReaderTest`, `TenantCensusWireTest`, Analytics
`GovernmentHistoricalFactsTest`/`SourceCompletenessCheckpointTest` and actual
Government→School delivery. They cover changed SQL/schema paths, existing tenant
and operation grants, context revisions, census and continued partial reporting.
Journal/Timetable/Contingent reader implementations and permissions do not change;
their source projections still use existing contracts, never this partial cursor.
Unchanged pure draft/roster/session and broader/full/image/release/model suites are
excluded. Synthetic institution/staff/territory/authority fixtures qualify local
mechanics only. Commands, receipts, counts, hashes, failures and exclusions belong
in `evidence/academic-structure-capture/`; unexecuted checks are never a pass.
