# Enrollment capture: historical contract gate

Continuation Q1 was answered `approve_proposal` by `codex:coordinator` in this
same execution. The gate is resolved. The initial stop and proposal below are
retained as historical evidence; the current implementation and qualification
are described in [enrollment-capture.md](enrollment-capture.md).

Execution: `edufy-eco-v2-I20-enrollment-capture@cd42bc18595f executor.1`.

Status: **BLOCKED / decision**, before executable changes. This document records
the stop required by the execution-input's owner-approved local-contract
constraint. It approves no interface, installs no capture and qualifies no SQL
behavior. The initial worktree was clean.

## Established authority and the remaining decision

[Source Coverage Design §3.1](../../../../docs/03_Dev/Government_Source_Coverage_Design.md)
assigns the shared School cursor and local reporting port to SchoolOrg and
enrollment capture registrations to Contingent. Its accepted D1 establishes the
committed-prefix direction and counter-first order. D5 concerns annual
publication; it does not specify the local capture port. That citation mismatch
does not invalidate the accepted ownership direction.

The execution-input explicitly permits minimal institution-level invalidation
metadata and excludes student identity and source values. That permission is
sufficient to propose the seven-column marker below. No additional sensitive
history policy is presumed necessary for those authorized institution-only
markers. [I20 contract §6 M8](../../../../docs/03_Dev/design/ecosystem-iterations/I20-contract.md)
continues to gate sensitive history and production reporting/disclosure, which
are outside this prerequisite.

The missing artifact is the **owner-approved cross-module capture contract**:
the public local interface and its SQL caller/registration/custody boundary.
The execution-input requires an owner-approved local contract. The required
[delivery contract](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md),
under “Общий контракт исполнителя”, additionally says that the contract owner
finalizes interface/operation names before code. Neither the accepted high-level
design nor the inspected installed source supplies that concrete contract.
Creating and treating the proposal below as approved would decide a new public
and privileged cross-owner surface on the executor's own authority.

## Inspected source evidence

| Source | Observation and implication |
| --- | --- |
| SchoolOrg `src/Contracts/` file listing and `src/SchoolOrgServiceProvider.php` | No reporting-capture Contract or binding was found on this bounded surface. Existing roster/session admissions concern different sensitive reads. |
| SchoolOrg `src/Domain/Registry/RegistryCapture.php` and `RegistryCaptureCut.php` | An internal committed-cut reader and canonical uint64/epoch value exist. They are outside the public Contracts surface and expose no cross-module mutation participation API. |
| SchoolOrg migration `2026_11_07_010000_create_school_registry_capture.php` | The trigger-only begin routine accepts `org_schools`, or network DELETE. The row routine accepts only `org_schools`. Immutable custody guards require nested owner execution. Calling these routines for an enrollment relation is rejected. |
| SchoolOrg migration `2026_11_07_020000_create_school_academic_structure_capture.php` | Begin/row routines accept only `org_academic_years` and `org_classes`. The extension preserves the shared counter and global ordinals; it deliberately registers no Contingent relation. |
| SchoolOrg `docs/registry-capture.md` and `docs/academic-structure-capture.md` | The accepted six-/seven-column allowlists describe SchoolOrg markers. Both retain unknown baseline/coverage and exclude sensitive source versions. Neither defines the cross-module port. |
| Contingent `src/Application/Enrollment/EnrollmentWriter.php` | School/class INSERT and UPDATE paths already take episode, pair-advisory and order locks. Adding only a DML trigger would not establish counter-first order for these callers. |
| Contingent `src/Application/Enrollment/ActivateEnrollment.php` and `src/Domain/Fsm/Guards/CanActivateEnrollment.php` | Activation creates both grains through the named creation action. Its guard acquires the pair advisory lock before INSERT. Its existing audit/event behavior must remain atomic. |
| Runtime `packages/runtime/src/StateMachine/NamedStateMachine.php::fire` | The shared engine locks its subject before invoking owner guards/actions. A lock first acquired inside EnrollmentWriter is too late for enrollment subjects. This runtime file is read-only and outside the write set. |
| Contingent `src/Application/Transfer/TransferProcessHandler.php` and `src/Domain/Fsm/Guards/TransferGuard.php` | Transfer accept/complete/cancel call the enrollment owner. Endpoint checks can lock enrollment rows before those actions. Notification delivery is deferred after commit by `HttpTransferNotifier`; that behavior must be preserved. |
| Contingent `src/Infrastructure/Enrollment/EnrollmentWriteGuard.php` and `src/Domain/Models/HasEnrollmentWritePath.php` | Named-edge guards cover Laravel/ORM writers and explicit isolated fixtures. They do not intercept independent PDO, so they cannot substitute for SQL capture. |
| Contingent migrations `2026_09_13_020103`, `2026_09_13_020104`, `2026_09_14_060202`, `2026_09_27_100010` | The inspected class/school/order foreign keys use restrictive deletion. No incoming cascade mutating either enrollment grain is established by these files. Installed PG catalog coverage remains unverified; no artificial cascade is proposed to manufacture coverage. |
| Contingent migration `2026_10_11_120000_k1_canonical_reference_contingent.php` | Both grains have row-level canonical-reference checks. Future capture must roll back with their failures. |
| Contingent `src/Infrastructure/Erasure/ContingentRetainHandler.php` | Existing enrollment-history retention is preserved. It is not an approval for a new reporting-history policy. |
| Contingent `src/Infrastructure/Reporting/ContingentSourceCheckpoints.php` | Observations explicitly retain missing baseline/frontier gaps and partial completeness. Capture installation must not promote them. |
| SchoolOrg `tests/Feature/Boundary/AcademicStructureCaptureOwnerTest.php` and its PDO worker | Existing tests supply a reusable pattern for actual runtime LOGINs, independent writers, counter waits, global ordinals, rollback, custody and unknown baseline. Their presence is not a new test result. |

Paths and SHA-256 bindings for the decisive inspected sources, plus the inspected
Contracts directory listing, are in
[source-bindings.json](evidence/enrollment-capture/source-bindings.json).
These are static source observations, not evidence of an installed PostgreSQL
catalog, current production grants, historical completeness or runtime PASS.

## Concrete proposal for the owner decision

Everything in this section is **proposed, unapproved and unimplemented**.

1. SchoolOrg owns `SchoolOrg\Contracts\ReportingCapture`, with
   `lockBeforeMutation(): void` and `capture(): ReportingCaptureCut`. The cut DTO
   lives in Contracts, carries only the existing epoch and canonical decimal
   uint64 cursor, and has epoch-aware equality. The existing internal reader
   shares the same underlying singleton; no second counter/epoch is created.
   Locking requires the caller's active local SQL transaction, locks the existing
   counter before other owning locks and grants no report authority. Reading
   refuses a caller's provisional mutation, as the current internal reader does.
2. SchoolOrg owns the SQL participation API for advancing that same counter and
   allocating its next global ordinal. Contingent owns its enrollment statement/
   row trigger functions, registrations and marker table. The API's security
   contract permits only trusted registered capture-trigger execution; direct
   runtime invocation, forged registration and marker/counter modification must
   fail even after blanket CRUD/EXECUTE regrants. It must not be a generally
   callable definer accepting arbitrary caller-supplied mutation metadata.
   Exact SQL implementation and its privilege proof follow owner approval; this
   document asserts no working security mechanism. SchoolOrg reads/writes no
   Contingent business rows. No new runtime role, cross-service grant or HTTP
   operation is proposed.
3. Contingent owns `school.idt_enrollment_capture_changes` with exactly:
   `epoch`, `cursor`, `ordinal`, `dataset`, `operation`, `before_school_id`,
   `after_school_id`. Dataset is `school_enrollment` or `student_enrollment`;
   operation is INSERT/UPDATE/DELETE. INSERT has only the after institution,
   DELETE only the before institution, UPDATE both. There is no FK to live rows.
   No student, episode, class, order, actor, staff or other human identifiers,
   source values, effective dates, SQL text, timestamps or credentials are
   retained. Whole-school invalidation requires none of those values. No new
   retention/cleanup/erasure rule is proposed.
4. Both enrollment relations register all INSERT/UPDATE/DELETE effects, including
   bulk/direct PDO and real installed FK effects. ALWAYS capture/custody guards
   reject TRUNCATE, bypass and forgery. Counter, ordinal and marker are in the
   source transaction; constraints, savepoints and rollback undo them together.
   Existing rows receive no backfill; baseline/coverage stay unknown. Used
   custody refuses destructive downgrade.
5. Contingent arranges capture locking before the shared FSM subject lock and
   before activation's advisory lock, using its own entry/registration boundary
   and the new SchoolOrg Contract. SQL triggers additionally fence independent
   DML before row effects. An action-level lock alone is insufficient. No chassis
   edit, remote IO under locks or change to existing enrollment authorization,
   events, audit, tenant switching or notification timing is authorized by this
   proposal. Feasibility and every actual entrypoint must be proved in the
   implementation; no ordering proof is claimed here.

**Decision requested from the SchoolOrg and Contingent contract owners:** approve
this bounded public/custody contract for implementation, or supply a different
approved contract with equivalent ownership, minimality and security guarantees.
This is not a request to reapprove source design D1–D6 or to invent M8 policy.
No external path expansion is requested. The authorized owner module docs can
hold the approved contract; existing plan recording remains the coordinator's job.

## Qualification left unexecuted

No test was created or discovered, so no test-ledger entry was added. V1 was not
run, as instructed. Manual V2 is **NOT_RUN**, not pass/fail: dependent executable
work stopped at the contract gate. No Docker, migration or suite was started.

After the decision, implementation must select and register actual tests before
discovery. V2 still requires scoped SchoolOrg/Contingent unit and guarded PG16
integration and affected Analytics/Government consumers via sequential
`tools/bin/suite` tuples. It must cover every included real writer, the installed
FK catalog and actual cascade or restrictive effects, named FSM/prelock paths,
shared registry/academic/enrollment ordering, commit/rollback/savepoints,
canonical/FK failures, custody and cross-owner permission negatives after regrants,
the exact marker-column allowlist, no identity/value retention and unknown
baseline. Retain failures, receipts, counts, hashes and explicit exclusions.
None of those runtime outcomes follows from this document or prior GREEN evidence.
