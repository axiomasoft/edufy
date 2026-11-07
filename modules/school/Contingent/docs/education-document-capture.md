# Bounded education-document invalidation

This I20 prerequisite extends the accepted SchoolOrg committed cursor through
its [local ReportingCapture contract](../../SchoolOrg/docs/reporting-capture-port.md).
Contingent owns EducationDocument source DML, registration and marker custody.
Accepted Source Coverage Design §3.1/D1 assigns education documents to Contingent;
D5 governs annual staging/publication and is not implemented by this capture.
Government's jurisdiction/authority epoch remains separate.

## Exact source and durable metadata

SchoolOrg migration `2026_11_07_110000` registers
`school.idt_education_documents`. Contingent migration `2026_11_07_120000`
captures every INSERT/UPDATE/DELETE row effect, including no-op, timestamp,
receipt and attachment-reference updates. This conservative choice covers
Analytics' actual school/year, certificate-kind, issued-date and honors
dependencies without copying their values or relying on an ORM observer.

`school.idt_document_capture_changes` has exactly six columns: `epoch`,
`cursor`, `ordinal`, `operation`, `before_school_id`, `after_school_id`.
INSERT retains only the new institution, DELETE only the old institution,
UPDATE both, including school moves. No FK to a live source can erase a marker.
No student/person/actor/document/year/order/file identity, document contents,
kind/level/honors/registry/blank/receipt/source values, dates, SQL text,
credentials, writer identity or timestamps enter custody. These markers cannot
reconstruct source rows, counts or historical existence. No cleanup or retention
policy is introduced.

## Included actual writers and cascade boundary

The bounded search of Contingent source/migrations finds the unrestricted,
tenant-scoped `EducationDocument` model and its query builder, but no dedicated
issuance/update service. ExportStudentFile reads documents; attachment visibility
denies public publication; ContingentRetainHandler returns retain without
document deletion. Their existing permission/retention behavior is preserved.

| Surface | Capture and qualification |
| --- | --- |
| Mutable EducationDocument and query builder | Every source column update, INSERT and DELETE; tenant scoping and existing constraints remain. |
| Owning runtime PDO | Multi-row/bulk INSERT, CTE UPDATE, UPSERT, COPY, PG16 MERGE, identity corrections, school moves and DELETE inherit statement/row triggers independently of framework hooks. |
| Installed FK graph | Exact outgoing edges reference school, academic year, enrollment order and replaced document; the replacement edge is also the only incoming document edge. All deletes are RESTRICT and updates NO ACTION. The owner test rejects unexpected edges/policies and executes rejected parent deletes and document-ID replacement. No cascade or SET NULL mutates a document in this installed graph. |
| Actual reporting consumer | Analytics' bound GovernmentSchoolFacts Contract still counts certificates/honors by school/year/date. Duplicates are excluded. These counts remain partial without independent source coverage. |

## Ordering, security and installation

Order is shared School counter → owning rows/reference locks → local audit/outbox.
DocumentCaptureLock is installed before existing Contingent connection guards;
it fences application SELECT FOR UPDATE/NO KEY UPDATE/SHARE/KEY SHARE on document
rows. Autocommit and alternate-connection prelocks are refused. Ordinary reads,
other owners' locks and function-definition DDL do not acquire this fence.
Independent SQL prelock callers must obey the same counter-first contract;
arbitrary reversed PDO locks retain normal PostgreSQL rollback/retry obligations.
No HTTP/Files/Notifications IO is added under a transaction or lock.

Statement triggers acquire the accepted counter before row effects; row triggers
append through SchoolOrg's INVOKER SQL port. Every owner shares one transaction
cursor and global ordinals. Empty statements may advance the cursor without
inventing markers. Source, counter and markers roll back together on constraint,
canonical-reference, savepoint or transaction failure. Independent processes
cannot overtake an unresolved earlier writer.

Contingent definer triggers validate exact source relation/phase, use
`pg_catalog` search path and align ownership with the existing custody owner.
Nested immutable guards validate the current cursor/ordinal. ALWAYS source and
custody triggers refuse TRUNCATE, including trusted administrator TRUNCATE.
Blanket CRUD/EXECUTE regrants do not permit marker forgery, port elevation,
capture disabling, owner changes or replication bypass. Missing custody/counter
and uint64 cursor/bigint ordinal exhaustion fail atomically.

Installation locks the existing counter through ReportingCapture before the
document relation. It preserves the old epoch/prefix and creates no old markers.
Empty and retained installations keep historical_baseline/source_coverage unknown;
the original epoch start does not witness document history. Used custody refuses
destructive downgrade. Registration and shared-port downgrade refuse installed
dependents. Older registration up/down paths preserve documents. Restore must
preserve all installed owners' sources, shared epoch/counter and marker custody
together. Trusted DDL/import/bypass/partial restore cannot certify an intact epoch;
no repair/reseed or production rollout is supplied.

## Verification boundary

Tests were registered in the active ledger and owning boundary declarations
before discovery. [tuples.json](evidence/document-capture/tuples.json) selects
scoped owner unit and guarded PG16 tests, existing registry/academic/enrollment/
staff/Journal capture, document constraints/permissions, Analytics partial-source
consumers and Government's incomplete-source rejection. Synthetic canonical
accounts/policy and source fixtures prove local mechanics only. No foreign
runtime application is started for GovernmentSchoolDeliveryTest; its transport
journey is excluded under this input's constraint. The actual local reporting
Contract and Government negative consumer are included.

Exact commands, failures, completed receipts, case/assertion counts and candidate
hashes belong in [verification.json](evidence/document-capture/verification.json).
V1 belongs to the conductor. This result supplies no historical baseline,
completeness/closure, source session, processing/disclosure permission, sensitive
source history, Files/AI recovery, production activation or full I20 qualification.
