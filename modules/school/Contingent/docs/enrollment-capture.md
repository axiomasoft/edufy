# Bounded enrollment invalidation

This I20 prerequisite captures future mutations of Contingent's two enrollment
grains through the approved
[SchoolOrg local port](../../SchoolOrg/docs/reporting-capture-port.md).
Continuation answer Q1 approved the bounded contract; the earlier
[gate document](enrollment-capture-contract-gate.md) and static evidence are
preserved as history. No student identity or source values enter capture custody.
No source session, baseline witness, period closure, report authority, sensitive
history policy, production activation or parent I20 completion follows.

## Exact source and metadata

Contingent migration `2026_11_07_040000` registers every INSERT/UPDATE/DELETE on
`school.idt_school_enrollments` and `school.idt_student_enrollments`, including
no-op/timestamp updates. Statement triggers fence before row effects; row
triggers append through the SchoolOrg cursor/ordinal API in the same transaction.
Empty statements/UPSERT/MERGE may conservatively advance the counter without
fabricating row markers. Bulk SQL, CTE, COPY, UPSERT, PG16 MERGE, corrections and
DELETE inherit the same coverage independently of ORM hooks or named-edge guards.

`idt_enrollment_capture_changes` contains exactly `epoch`, `cursor`, `ordinal`,
`dataset`, `operation`, `before_school_id`, `after_school_id`. Dataset identifies
`school_enrollment` or `student_enrollment`; operation is INSERT/UPDATE/DELETE.
Only the new institution is present on INSERT, only the old on DELETE, both on
UPDATE, including school corrections. IDs identify institutions only. No student,
episode, class, order, actor, staff, source value, effective date, timestamp, SQL
text or credential is retained. No FK to live rows can erase invalidation markers.
This metadata cannot reconstruct enrollment counts, source values or past episodes.

The installed seven outgoing source FKs reference schools/classes and both grains'
entry/exit orders. PG16 owner tests confirm restrictive/no-action DELETE and
UPDATE policies. There is no FK cascade or SET NULL that mutates either enrollment
grain in the installed schema. Actual school/class parent DELETE failures roll
back their tentative capture and leave enrollment markers unchanged. Registry's
network SET NULL and academic room/staff exclusions retain their existing owning
tests; no artificial enrollment cascade is created to claim coverage.

## Real owner writers and prelocks

| Surface | Capture and ordering |
| --- | --- |
| `ActivateEnrollment` / `EnrollmentService::activate`, including real activation wire | Existing named creation, pair lock, order check, both grains, audit and event remain intact. The pair lock is fenced before execution. |
| `EnrollmentWriter` episode open/close, status and education-form mutation | Existing row/pair/order prelocks take the counter first; SQL triggers capture every actual source row effect. Leave-only records are not a new dataset. |
| Transfer accept/complete/cancel and transfer endpoint guards | Transfer subject/endpoint rows and transfer advisory keys are fenced before execution; existing tenant switching, events and after-commit notifications remain unchanged. |
| Class assignment/reassignment, leave/return, promotion/retention/graduation, form/attestation and expulsion | Their shared FSM takes source/transition subject locks through the same owner guard before guards/actions; nested writes share one counter/ordinal sequence. Existing validation, audit, group-membership and outbox behavior remain intact. |
| Laravel ORM/query builder and independent runtime PDO | Existing named-edge restrictions remain. SQL capture covers PDO regardless of Laravel hooks and captures both grains' unrestricted database CRUD surface. |

`EnrollmentCaptureLock` is attached to Laravel connections by Contingent's
provider before the existing write guard. It fences the actual owner SELECT FOR
UPDATE/NO KEY UPDATE shapes for school/class episodes, transfer/expulsion/leave/
class-transfer subjects and orders, plus bound `enrollment:` / `transfer:`
transactional advisory keys. It uses `ReportingCapture::lockBeforeMutation()`
before the intercepted statement executes. An alternate Laravel connection is
refused for those prelocks rather than silently locking the wrong connection.
Autocommit prelocks are refused by the active-transaction contract. Ordinary
source reads and unrelated locks acquire no new capture lock.

This placement precedes `NamedStateMachine`'s subject lock without changing the
chassis or wrapping it in another transaction. Its existing policy-denial audit
and after-commit effects retain their transaction boundaries. No HTTP, Files or
Notifications IO is introduced under a SQL lock. Independent SQL callers that
explicitly prelock source rows must obey the same counter-first contract;
arbitrary reversed PDO transactions retain ordinary PostgreSQL rollback/retry
requirements, never a bypass or missing-marker allowance.

The enrollment write guard permits only the exact owning capture migration's
installation DDL prefix and trusted `Migration::up` file frame. Its trigger bodies
contain TRUNCATE/DML tokens but perform no source DML during installation. Other
migrations and application writes retain the existing named-edge rules. Existing
INV95 negatives and real activation regressions pass with this narrow exception.

## Custody and unknown baseline

Contingent's definer triggers validate their exact source relation and phase,
use `pg_catalog` search path and align with the existing capture custody owner.
Contingent owns its trigger definitions and marker table; SchoolOrg owns counter
participation. The SQL port is INVOKER, not a generally callable privileged writer.
Marker custody permits only nested owner-trigger INSERTs matching the current
counter/ordinal. Runtime cannot forge/reset/delete custody, disable triggers,
change owners/replication role or invoke the port successfully after blanket
CRUD/EXECUTE regrants. ALWAYS triggers refuse TRUNCATE; administrator TRUNCATE
is tested as well. Cursor/ordinal exhaustion fails closed.

Counter, markers and source effects roll back together, including savepoints,
canonical-reference/FK/state failures and late event-publication failures. Registry,
academic and both enrollment grains share one cursor per transaction and global
ordinals. Independent runtime writers cannot overtake an unresolved earlier writer.

Installation locks the shared counter through its Contract before source relations,
preserves the old epoch/prefix and invents no old markers. Even retained nonempty
or empty installations keep `historical_baseline=unknown` and
`source_coverage=unknown`; the epoch's original start is not an enrollment-start
witness. Used marker custody refuses destructive downgrade. Existing retention
and partial source observations remain unchanged; no TTL/erasure policy is invented.
Restore must preserve source data, shared counter and all installed owners' markers
together; lost custody fails closed and does not certify missing history.

## Verification and exclusions

Tests were registered in the active ledger and owner boundary declarations before
discovery. Selection covers SC-ENROLL, SC-TRANSFER, SC-EXPULSION, SC-LEAVE,
SC-PROMOTION, class/form transitions and enrollment-order ownership. New unit tests
cover the public cut and owner prelock shapes. New guarded PG16 owner tests use
actual `school_runtime` LOGINs and independent processes, including a real form
FSM, pre-row/pair blocking, commit/rollback, mixed-grain ordering, custody after
regrants, forged-trigger denial, real FK policies, exhaustion and legacy upgrade.
Canonical accounts and school roles are explicit synthetic fixtures.

Existing registry/academic/census, activation/concurrent activation/wire/order,
transfer races, leave/form/class/expulsion/promotion, Analytics partial-history
and actual Government↔School delivery regressions were selected before running.
Failures and local fixture repairs are retained. Successful cases are selected
individually across the original batch and necessary scoped corrections; an
earlier failed batch is never relabeled passed. Exact receipts, assertion counts,
case IDs, source hashes and exclusions are in
[verification.json](evidence/enrollment-capture/verification.json).
The accepted union contains 223 distinct tests and 1,808 assertions, including
20 new PG16 enrollment owner cases. Original command output is archived as `.txt`
so it remains visible to Git; its bytes are unchanged from the captured output.

Unchanged draft/session/roster/full/image/release/model/package campaigns are
excluded, as are Journal/staff/documents capture, historical reconstruction,
completeness/closure, source sessions, Government authority/publication changes,
processing/disclosure rights, legal policy and production activation. Existing
deferred tests remain visible in runner receipts and are not counted as passing.
