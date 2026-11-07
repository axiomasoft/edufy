# Journal reporting capture: writer qualification gate

Execution: `edufy-eco-v2-I20-journal-capture@3d59a9d3d1ad executor.1`.
Inspected HEAD: `fe5fe0372223cadb612a4d0de2758bc02a86d135`.
Status: **BLOCKED — complete included writer qualification is not established**.
Evidence level: static source inspection only; no runtime result is claimed.

The execution-input requires stopping with evidence when safe minimal capture or
complete included writer coverage cannot be established. Its iteration constraint
also says: “No HTTP/Files/Notifications IO inside SQL transaction/lock” and
“Do not invent it, broaden scope or substitute mocks to force a green result.”
The included mark and attendance workflows below reach foreign ports while holding
their owning transaction/locks. Their configured adapters cannot positively qualify
those workflows, and this input supplies no replacement owning recovery protocol.

Only this gate and its source bindings are added. No capture registration,
prelock, migration, marker table, public interface, grant or runtime binding is
changed. The existing School prefix and all previous evidence remain intact.

## Accepted authority retained

[Source Coverage Design §3.1/D1](../../../../docs/03_Dev/Government_Source_Coverage_Design.md)
assigns the shared School cursor and local reporting port to SchoolOrg and
attendance/mark registrations and source writes to Journal. D5 concerns annual
publication; the input's D5 attribution does not change the accepted capture
ownership or order. This is a citation correction, not a request to reapprove D1–D6.

The accepted [ReportingCapture port](../../SchoolOrg/docs/reporting-capture-port.md)
already exists. Its `lockBeforeMutation()` locks the default-connection counter
inside the caller's transaction, before owning row/advisory locks. A DML trigger
alone cannot precede locks already taken by the application. A prelock inserted
before these existing locks would also remain held across their subsequent
foreign-port calls. Disabling the wire guard is not an admissible solution.

Institution-only invalidation is explicitly authorized by this input. No new
personal-data policy is requested for such markers. Sensitive history, report
authority, sessions, closure, historical completeness and production activation
remain outside this bounded prerequisite, as in the
[I20 contract §§5–6](../../../../docs/03_Dev/design/ecosystem-iterations/I20-contract.md).
Government's separate jurisdiction epoch and official custody remain independent.

## Decisive source observations

Line references and hashes are bound in
[source-bindings.json](evidence/journal-capture-gate/source-bindings.json).
These observations describe source paths, not an installed PostgreSQL catalog or
a successful provider operation.

| Included path | Observed predecessor and foreign call | Qualification gap |
| --- | --- | --- |
| `MarkAttendance::declare` → `AbsenceProofGate::link` → `ApplyAbsenceEpisode` | The transaction starts at `MarkAttendance.php:65`, takes the attendance advisory lock, creates the episode and calls proof linking at line 77 before applying attendance. `AbsenceProofGate` invokes Files attach/read when a file is supplied. | Proof-linked declaration cannot be qualified as a successful configured writer by replacing Files with a no-op. Fileless declaration is a distinct path and cannot stand in for it. |
| `ReviewAndReturn::return` | Transaction at line 29; submission row lock at line 30; actual `MarkWriter::record` at line 46; Files archive at line 49, before commit. | Real mark insertion and submission transitions precede a foreign operation that the transaction guard refuses. Moving archive after commit would change the current atomic failure behavior. |
| `ConfirmAiCheck::confirm` → `CurrentMarkWriter::recordAiConfirmed` | Transaction/submission lock at lines 33–34; AI read/decision at lines 43–48; mark call at line 51; Files archive and another AI read at lines 77–79. The mark writer also requires `isAttested`. | Default AI adapters are unavailable; explicit HTTP adapters require a caller-owned AI context and still encounter the transaction guard. There is no supplied trusted School→AI admission/recovery input for this writer. |
| `FinalizeTerm` → `StatementArchive::finalize/store`, including year/exam finalization | Statement transaction at line 42, statement/final-mark advisory locks at lines 43/54, mark callback at line 56, then optional Files attach and unconditional archive at lines 99/101. | Even unsigned/no-input finalization calls archive before commit. A signature-free fixture does not remove the archive dependency. |
| `FinalizeTerm::correct` → `StatementArchive::correct/store` | Correction transaction/advisory/mark lock at lines 241–243; correction INSERT at line 257; archive correction then locks the old statement and stores a revision with Files archive. | Corrections belonging to an archived statement have the same unresolved foreign-effect boundary. An unarchived mark correction is not coverage of this branch. |

`JournalServiceProvider.php:215–225` binds Files to its HTTP adapters and defaults
AI ports to named unavailable implementations unless an explicit caller-owned
context is supplied. `HttpFilesArchiveAttachments::archive` calls `WireClient`;
`WireClient.php:99–100` refuses requests inside a transaction. The probe installed
by `OutboxServiceProvider.php:84–95` checks resolved connections. This source
inspection establishes why a configured positive path is missing; it is not a
new runtime reproduction or an observed test failure.

Existing `JournalFixture.php:36–39` explicitly scripts Files and canonical account
history. `ScriptedFiles` implements local successful attachment/archive effects.
Those fixtures can prove local SQL/tenant/rollback mechanics, as allowed by the
input, but do not supply the missing foreign workflow protocol. The existing
`AiAssessmentConfirmContourTest.php` expects `CapabilityUnavailable` and no mark
from `ConfirmAiCheck`, even with a successful AI contract-double proposal. Its
source is useful negative coverage; it was not executed in this stop.

## Owner inputs needed before dependent implementation

The decision is how to qualify the complete included writer set while preserving
its existing atomic failure behavior and the prohibition on foreign IO under
locks. It is not a choice of a private helper or marker-column name.

1. **Journal + Files:** an approved, available pre-lock attachment/archive
   participation and recovery contract for absence proofs, submissions and
   finalized statements. It must specify exact object/version binding, visibility
   of not-yet-committed objects, local commit/rollback obligations, stable operation
   identity and status/reconciliation for lost replies. Existing append-only
   statements, retention holds and source-retention behavior must survive.
2. **Journal + AI + Identity:** the actual request-bound School→AI principal/
   delegation carrier and exact confirmation/outcome binding, with IO outside SQL
   and recovery of the same accepted decision before local mark application.
   An actor ID, teacher role or synthetic credential cannot supply that admission.
3. **Coordinator:** admit those actual owning revisions for this execution, or
   explicitly revise the qualification contract to a smaller SQL-only proof with
   synthetic collaborators and rollback-only configured IO-dependent paths. This
   executor has not silently adopted that narrower interpretation of “complete
   included writer coverage.”

Supplying the foreign protocols can require separate work in Files, AI, Identity
and their producer contracts, which are outside this write set. This gate does
not propose new operation names, schemas, grants, credentials or an implementation
in those owners. Moving calls across commits, adding an after-commit callback,
persisting credentials, bypassing the guard or excluding the affected branches
would not preserve the required contract on the executor's own authority.

## Unexecuted qualification

No executable change or new test was made, so no test discovery or ledger
registration was performed. V1 belongs to the conductor and was not run. V2 is
**NOT_RUN** at this gate, with no runtime verdict; no old GREEN is transferred to
this candidate. There was no suite, Docker, migration or setup attempt and no
environment failure is asserted. Static evidence checks are recorded separately
in [verification.txt](evidence/journal-capture-gate/verification.txt).

After resolution, select the owning scenarios `SC-JOURNAL-001/002`,
`SC-ATTENDANCE-001`, `SC-HOMEWORK-001` and `SC-TERM-003` before testing. Preserve
manual attendance and episode apply/revert/restore, current/AI/correction/final
marks, lifecycle mark deletion, mutable attendance/raw SQL/bulk writers, existing
tenant/canonical guards and late-event rollback. Register any new tests before
discovery. Through sequential scoped `tools/bin/suite` tuples and guarded PG16,
qualify the actual FK graph/cascades, all included writer paths, shared committed
cursor/ordinals, two independent writers, prelock order, rollback/savepoints,
custody/forged-trigger/privilege negatives after regrants, exact marker columns
without people/source values, upgrade/downgrade compatibility and unknown
baseline. The staff registration's replacement allowlist needs a Journal-aware
legacy reinstall check. These are outstanding implementation obligations, not
additional proven blockers or new acceptance results.

Affected Analytics/Government checks must continue to reject promotion of retained
partial observations to complete reporting. No source session, historical witness,
processing/disclosure authority, full I20 outcome or activation follows from this
gate. Plans, prior ledger/evidence prefixes and commit ownership stay with the
coordinator/registrar.
