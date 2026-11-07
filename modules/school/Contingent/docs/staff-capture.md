# Bounded staff invalidation

This I20 prerequisite extends the existing SchoolOrg committed cursor through its
[local reporting port](../../SchoolOrg/docs/reporting-capture-port.md).
Contingent owns the registration triggers and marker custody. The execution-input
authorizes institution-only invalidation; no staff/person identifiers or source
values enter these markers. This is no historical baseline, completeness proof,
processing/disclosure grant, source session, production activation or full I20.
Government's authority epoch remains independent.

## Exact registration and custody

Accepted Source Coverage Design §3.1/D1 requires all INSERT/UPDATE/DELETE effects.
Following enrollment's conservative registration, migration `2026_11_07_060000`
captures every such effect on `school.idt_school_staff`, including no-op,
timestamp/profile/workload/provenance updates. Employment (`hired_at`, `fired_at`,
`is_active`), category (`qualification_category`, `category_assigned_on`) and
`education_level` are therefore covered without relying on a named command or ORM
observer. Profile updates add only invalidation metadata; no profile values are
copied. `EducationDocument` is a separate student dataset and is excluded.

The six-column allowlist of `school.idt_staff_capture_changes` is exactly
`epoch`, `cursor`, `ordinal`, `operation`, `before_school_id`, `after_school_id`.
INSERT has only the after institution, DELETE only the before institution,
UPDATE both, including school moves. No FK to live sources can erase a marker.
No staff/user/actor/verification/class IDs, dates, education/category/employment
values, timestamps, SQL text, credentials or writer identity are retained.
No cleanup, TTL, retention or legal policy is invented.

SchoolOrg migration `2026_11_07_050000` extends only the INVOKER relation allowlist;
it preserves the epoch, prefix, ordinal allocator and existing two enrollment
registrations. Contingent definers validate exact relation/phase, use
`pg_catalog` search path and align ownership with the existing custody owner.
Nested owner-only immutable guards reject direct DML and forged runtime trigger
participation even after blanket CRUD/EXECUTE regrants. ALWAYS triggers deny
TRUNCATE. Counter/ordinal exhaustion and missing custody fail closed. Runtime
gains no new role, ownership, DDL, cross-service access or report permission.

## Verified repository writer boundary

| Current owning surface | Capture and prelock obligation |
| --- | --- |
| `VettingProcessHandler::submitAction` and `fastTrackAction` | First-or-create staff INSERT; submission's conditional deactivation UPDATE. Existing policy, canonical references and verification uniqueness remain. |
| `VettingProcessHandler::resolve` via approve/reject FSM edges | Employment UPDATE, verification state, audit and existing event remain in the same transaction. The FSM verification prelock is fenced before execution. |
| Bound `PlatformBanStaffMembershipWriter` | All four local deactivate/restore methods, including bulk platform operations and per-school mutations, keep their current predicates and tenant permissions. |
| Sanction event and reconciliation callers | Existing projection advisory fence precedes inbox/progress, user/ground locks and membership effects. It now takes the School counter first. Restoration provenance and manual-dismissal semantics remain unchanged. |
| Mutable `SchoolStaff`, query builder and runtime PDO | SQL statement/row capture covers bulk DML, CTE, COPY, UPSERT, PG16 MERGE, identity/school corrections and DELETE independently of framework hooks. |

Repository source search finds these application writers and unrestricted source
carriers. It finds no dedicated category/education command; mutable model and SQL
updates are real write surfaces. Contingent's CONTEXT describes four bound wire
membership commands, but the current provider/catalog only establish the local
interface and sanction composition. This slice does not claim those historical
wire command entrypoints, invent replacements or certify a deployed inventory.

`StaffCaptureLock` is attached before Contingent's existing connection guards.
It fences SELECT FOR UPDATE/NO KEY UPDATE on staff/verification/sanction subjects
and projection progress, plus the existing `contingent.sanction_projection` and
`contingent.staff_sanctions:` advisory keys. Alternate Laravel connections and
autocommit prelocks are refused by the same local transaction contract. Ordinary
reads and unrelated locks acquire no new capture lock. The independent enrollment
hook retains its classification. Explicit raw SQL prelock callers must obey
counter-first order; reversed arbitrary PDO transactions retain PostgreSQL
rollback/retry requirements, never permission to omit capture.

The installed-source FK expected from owner migrations is restrictive staff→school,
restrictive verification→staff, and staff DELETE→class homeroom SET NULL. Staff
DELETE now fences before the parent row; its homeroom-only UPDATE still produces
no academic marker. Room SET NULL retains its original fence exclusion. Registry,
academic and enrollment registrations and policies are unchanged.

## Atomicity, installation and qualification

The order is School counter → owning/advisory locks → source rows → local
audit/outbox. One transaction shares a cursor and global ordinals across registry,
academic, both enrollment grains and staff. Empty statements may advance the
cursor without row markers. Savepoints, FK/check/canonical failures and late
publication failures roll back source effects, counter and markers together.
No HTTP/Files/Notifications IO is added under SQL locks.

Installation takes the existing counter before the source relation, preserves
the old prefix and creates no markers for retained rows. Baseline and coverage
stay permanently unknown; retained employment observations stay partial. Used
staff custody refuses downgrade; the staff registration and original port also
refuse removal while their dependent capture remains installed. Coordinated
restore must preserve all installed owners' sources, shared counter and marker
tables. Administrative bypass/partial restore cannot certify an intact epoch.

Tests are registered in the active ledger and owner boundary declarations before
discovery. The selected scoped sequential batch is
[tuples.json](evidence/staff-capture/tuples.json). It includes the affected academic
staff cascade, enrollment, vetting, sanction projection, Analytics retained staff
history and Government's incomplete-source rejection. Synthetic canonical accounts,
reviewer roles and sanctions answers qualify local mechanics only. The academic
fixture uses canonical accounts supplied by owner fixture setup, avoiding its
previous foreign Identity runtime application. Foreign-runtime sanction-delivery
and Government-delivery tests are excluded by this input's explicit prohibition;
no new transport or production proof is claimed.

The [verification manifest](evidence/staff-capture/verification.json) retains
209 distinct passing cases and 2,451 assertions, including 20 new PG16 staff
owner cases. The initial package-sync preparation failure and the later legacy
fixture failure remain recorded; the failed batch is never relabeled passed.
Only the failing legacy-install method was rerun after its local connection-name
correction. Runtime code was unchanged after the original batch. Receipts, raw
JUnit, commands, exclusions and final source hashes are retained alongside it.
