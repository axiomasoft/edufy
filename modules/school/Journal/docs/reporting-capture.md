# Bounded Journal attendance and mark invalidation

This I20 prerequisite extends the accepted SchoolOrg-owned shared committed
cursor through its local `ReportingCapture` Contract. Journal owns the source
registrations and `jrn_reporting_capture_changes` custody. No second epoch,
report grant, source session, historical completeness or activation is introduced.

Continuation Q1 was answered **sql_only** by `codex:coordinator` in execution
`edufy-eco-v2-I20-journal-capture@3d59a9d3d1ad`. The earlier
[writer gate](reporting-capture-writer-gate.md) and its static evidence remain
historical snapshots. The approved qualification uses explicit synthetic
Files/AI/history/policy collaborators to exercise the real local SQL writers;
configured foreign paths remain unavailable and are checked for rollback only.
No live Files workflow, AI delegation or production principal is qualified.

## Registration and metadata

SchoolOrg migration `2026_11_07_070000` registers `jrn_attendance` and `jrn_marks`
through the existing INVOKER participation routines. Journal migration
`2026_11_07_080000` captures every INSERT/UPDATE/DELETE, including no-op,
timestamp and provenance updates. Conservative all-column registration covers
the accepted attendance date/status and mark created_at/numeric_value formulas
without attempting to classify reporting significance in application hooks.
Those formulas, null results and all existing source constraints remain intact.

The exact seven columns are `epoch`, `cursor`, `ordinal`, `dataset`, `operation`,
`before_school_id`, `after_school_id`. Dataset is `attendance` or `mark`.
INSERT carries only the after institution, DELETE only the before institution,
UPDATE both, including school moves. No source-row/session/assignment/episode,
student/person/staff/actor IDs, dates, grades, attendance values, source versions,
SQL text, credentials or observation timestamps are retained. No source FK can
erase markers. This metadata cannot reconstruct an educational history.
No cleanup, retention TTL, processing or disclosure policy is inferred.

## Writer order and custody

Order is School counter → owning row/reference/advisory locks → local source
effects and audit/outbox. SQL statement/row triggers cover runtime PDO, bulk,
CTE, UPSERT, COPY and PG16 MERGE independently of ORM guards. Journal's
`JournalCaptureLock` hook precedes its existing statement guard and fences:

- mark/attendance/submission/finalized-statement locking reads;
- submission/assignment shared reference locks used by `MarkRules`;
- attendance, statement, final-mark and statement-correction advisory keys.

Recognized prelocks require the default connection's active transaction. Plain
reads, other owners' row locks and unrelated advisory keys remain unfenced.
Explicit independent SQL callers must follow the same counter-first order;
arbitrary reversed PDO transactions retain PostgreSQL rollback/retry obligations.
The hook adds no foreign call and does not move any existing call across commits.
The wire transaction refusal remains active, including when provisional mark
effects precede a refused archive operation.

One transaction shares one cursor and global ordinals with registry, academic,
both enrollment grains and staff. Prelocking alone does not advance the cursor;
empty source DML can conservatively advance it without a marker. Savepoints,
constraints, canonical checks, denied writes and late-publication failures roll
back source effects, marker/counter and local audit/outbox together.

Trigger definers validate exact source relation and phase, use `pg_catalog`
search path and align to the shared custody owner. INVOKER participation never
elevates a direct runtime or forged-trigger caller, including after blanket
CRUD/EXECUTE regrants. ALWAYS triggers reject direct marker mutation, runtime
bypass and source/custody TRUNCATE. Exhaustion and missing custody fail closed.
Used Journal custody refuses downgrade; its registration and the shared port
refuse removal while dependent capture is installed. The older staff allowlist
preserves Journal during staff removal/reinstallation.
Reapplying the original port also preserves its installed later participants.

Installation preserves the old prefix and adds no retained-row backfill.
Historical baseline and source coverage stay `unknown`, even on an empty install.
The old epoch start is not a Journal capture-start or historical opening witness.
Compatible restore must preserve every installed owner's source, shared counter
and markers together. Trusted administrative DDL/import/bypass is outside runtime
custody and cannot certify an intact epoch after proof loss.

## Qualification boundary

Selected scenarios are `SC-JOURNAL-001/002`, `SC-ATTENDANCE-001`,
`SC-HOMEWORK-001` and `SC-TERM-003`. The new owner test uses guarded PG16,
actual `school_runtime` LOGINs and independent workers. It exercises manual and
episode attendance, restoration/deletion, current/corrected/final marks, homework
return and synthetic AI confirmation, retention and the real statement-entry
`mark_id SET NULL` effect. The installed FK graph must reject an unexpected
incoming cascade rather than silently treating it as covered.

The selected [sequential tuples](evidence/journal-capture/tuples.json) include
existing registry/academic/enrollment/staff compatibility, Journal source and
workflow regressions and Analytics/Government incomplete-source consumers. No
foreign `runtime_app`, full/image/release/model campaign or production workflow
is selected. Test files are registered before discovery. Exact receipts,
failures, counts, source hashes and qualification exclusions are retained in
the adjacent evidence directory; commands that did not run are never passes.

The [verification manifest](evidence/journal-capture/verification.json) selects
243 distinct passing cases and 2,366 assertions from the retained receipts.
Initial preparation, classifier and fixture failures remain recorded. Only the
affected failed selections and the added original-port compatibility case were
rerun; the accepted set does not relabel a failed batch as passed.

Capture implements the bounded §3.1/D1 prerequisite. D5 is annual publication.
The separate [GIA extension](gia-reporting-capture.md) now adds admission/result
invalidation with its own Journal custody and current evidence. Journal closure,
historical witnesses, personal source versions, Analytics sessions, Government
publication/disclosure and complete I20 remain outside both results.
Retained observations stay partial and diagnostic reporting
remains nonconfirmable under its existing independent admission.
