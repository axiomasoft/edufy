# Bounded Journal GIA invalidation

This I20 prerequisite adds institution-only invalidation for `jrn_gia_admissions`
and `jrn_gia_results` through the existing SchoolOrg `ReportingCapture` port.
Journal owns source DML, registrations and `jrn_gia_capture_changes` custody.
SchoolOrg's additive `2026_11_07_090000` registration and Journal's
`2026_11_07_100000` migration share the accepted epoch, committed cursor and global
ordinals with registry, academic structure, enrollment, staff, attendance and marks.
Separate GIA custody preserves the accepted attendance/mark table and its dataset
constraint. There is no new public PHP or wire interface, report grant or epoch.

The accepted Government Source Coverage Design §3.1/D1 assigns GIA to Journal;
D3 requires additional history and closure, and D5 is annual publication. This
result implements only the bounded invalidation prerequisite. It supplies no
personal source versions, historical reconstruction, baseline/closure witness,
source session, complete denominator, disclosure or production qualification.

## Durable metadata

The exact columns are `epoch`, `cursor`, `ordinal`, `dataset`, `operation`,
`before_school_id`, `after_school_id`. Dataset is `admission` or `result`.
INSERT retains only the new institution, DELETE only the old institution, UPDATE
both, including school moves. No FK points from custody to a live source.
There are no admission/result row IDs, students, persons, disciplines, years,
orders, actor identities, admission prerequisites/status, exam results, source
values, dates, content, credentials or observation timestamps in markers.
Every column update conservatively invalidates, including no-op and timestamp
updates; the capture does not copy those values. No retention/erasure policy or
cleanup is inferred. Existing Journal archive retention is unchanged.

Installation locks the shared counter before both GIA relations. It preserves
the old prefix, does not backfill retained rows and leaves `historical_baseline`
and `source_coverage` permanently `unknown`, including empty installations.
The old epoch is not a witness of when GIA history began.

## Actual included SQL surface and cascade closure

The bounded search covers Journal `src` and `database`, the registered lifecycle
handler and the existing Contingent/Government consumers. No dedicated GIA command
or external writer protocol is installed in that source surface. The mutable
`GiaAdmission` and `GiaResult` carriers, their query builders and owning runtime SQL
are the actual admitted writer surfaces. No workflow or authority is invented.

| Surface | Capture and existing behavior |
| --- | --- |
| Mutable GIA models and query builder | INSERT/UPDATE/DELETE, status/prerequisite corrections, result corrections and deletion; existing tenant and canonical-reference rules remain in force. |
| Owning runtime PDO and bulk SQL | All row effects of bulk, CTE, UPSERT, COPY and PG16 MERGE, identity corrections, school moves and DELETE. Empty DML can advance the shared cursor without a marker. |
| Installed FK graph | Admission references school, year and optional enrollment order; result references school, admission and discipline. All six delete policies are RESTRICT and update policies NO ACTION. The only incoming GIA edge is result → admission. No installed incoming cascade changes a GIA source. Unexpected edges or policies fail the owner test. |
| Canonical-reference triggers | Both sources still reject unrecognized student references. Failed constraints/parent mutations roll back the source, shared counter and markers. |
| Journal lifecycle registration | `JournalRetainHandler` returns retain, with no GIA deletion DML or fabricated marker. |

`SchoolAttestationCountsReader` still selects admitted decisions by school/year/date
and latest discipline attempts by date. The Contingent admission predicate and
academic-history reader retain their behavior. Those consumers do not turn this
metadata into retained source versions or complete annual facts.

## Locking, security and recovery boundary

Order is shared School counter → owning rows/reference locks → local audit/outbox.
`JournalCaptureLock` includes both GIA sources for UPDATE/NO KEY UPDATE/SHARE/KEY
SHARE reads on the active default transaction. The hook adds no foreign IO.
Independent SQL callers must also follow counter-first prelocking; arbitrary
reversed SQL retains PostgreSQL rollback/retry obligations.

Relation-validating Journal trigger definers use `pg_catalog` search path and
align with the shared custody owner. The participation routines remain INVOKER;
runtime direct calls and forged triggers cannot elevate even after blanket
CRUD/EXECUTE regrants. Six ALWAYS capture triggers preserve source/custody
TRUNCATE refusal and immutable marker custody. Runtime cannot disable capture,
become owner or use replication bypass. Existing source permissions still apply.
Missing custody/counter and cursor/ordinal exhaustion fail atomically.

GIA registration removal refuses while its capture function is installed; used
GIA custody refuses downgrade. The original port and older staff/Journal
registration reinstall/removal preserve installed GIA participation. Shared port
removal also refuses GIA. Coordinated restore must preserve all installed source
relations, the shared epoch/counter and every owner's markers. Trusted owner DDL,
imports, bypass and partial restore are administrative boundaries; this change
implements no gap repair, reseed or recovery certification.

## Verification

`JournalReportingCaptureOwnerTest` covers both GIA sources under guarded PG16 and
actual `school_runtime` LOGINs, with independent workers, all included SQL forms,
the installed FK/trigger graph, shared nine-grain ordinals, commit/rollback,
savepoints, constraints, permissions, immutable custody and legacy installation.
The model case checks the real admission/count Contracts and unchanged retention.
`JournalCaptureLockTest` covers all four row-lock modes and negative reads/locks.

The [scoped selections](evidence/gia-capture/tuples.json) include registry/academic,
enrollment/staff and attendance/mark regressions, SC-ATTESTATION-001, Contingent
graduation, Journal/Analytics partial checkpoints and the Government annual
negative consumer. Explicit synthetic Files/AI/history/policy collaborators qualify
local SQL only. Configured foreign-path refusal/rollback remains covered by the
existing Journal cases; live Files/AI execution and distributed recovery are not
qualified. Diagnostic reports stay nonconfirmable under independent admission.

The [verification manifest](evidence/gia-capture/verification.json) retains exact
failures, successful case selections, receipts, tests/assertions and candidate
hashes. Historical attendance/mark evidence is preserved and is not GIA evidence.
No full/image/release/model/upload campaign or V1 acceptance was run by executor.
