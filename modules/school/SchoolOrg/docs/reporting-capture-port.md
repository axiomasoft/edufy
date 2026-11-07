# Local School reporting capture port

The bounded enrollment contract was approved by continuation answer Q1
(`approve_proposal`, by `codex:coordinator`) for execution
`edufy-eco-v2-I20-enrollment-capture@cd42bc18595f`. The historical
[gate and proposal](../../Contingent/docs/enrollment-capture-contract-gate.md)
remain evidence of the earlier stop. This port implements the ownership direction
in Government Source Coverage Design §3.1/D1, not annual-publication D5.

`SchoolOrg\Contracts\ReportingCapture` resolves to `LocalReportingCapture`.
`lockBeforeMutation()` requires an active default-connection local transaction
and locks the existing `org_school_capture_epoch` singleton. It neither advances
the cursor nor manufactures a marker. Call it before acquiring owning row or
advisory locks; keep it until commit/rollback. `capture()` returns a Contracts
`ReportingCaptureCut` with the same existing epoch and canonical decimal uint64
cursor as the internal registry reader. It refuses provisional mutations in its
caller's transaction. Equality includes epoch; no cross-epoch numeric comparison
is provided. These operations authorize no report read or effect.

The SchoolOrg migration `2026_11_07_030000` supplies four SQL participation routines:

| Routine | Purpose |
| --- | --- |
| `org_reporting_capture_assert(regclass)` | Require nested trigger execution under the existing counter owner's identity and a registered ordinary Contingent enrollment/staff/education-document or Journal attendance/mark/GIA relation in schema `school`. Catalog registration does not read producer business rows. |
| `org_reporting_capture_begin(regclass)` | Lock the existing counter and advance once per transaction, sharing registry/academic cursors and ordinals. |
| `org_reporting_capture_next(regclass)` | Require this transaction's fence, increment the global ordinal and return epoch/cursor/ordinal. |
| `org_reporting_capture_current(regclass)` | Return the current transaction's epoch/cursor/ordinal for immutable marker custody validation. |

All four are **SECURITY INVOKER**, schema-qualified and use `pg_catalog` search
path. They never elevate a runtime caller, including one invoking them from an
untrusted trigger with a forged registered relation argument. Only the trusted,
relation-validating producer definer triggers run under the aligned custody
owner. Direct runtime calls remain denied after blanket EXECUTE regrants. The
original registry/academic routines remain restricted to their own relations.
SchoolOrg writes no Contingent source or marker rows. Contingent uses these SQL
routines and the PHP Contract; it does not mutate the counter directly.

Installation preserves the existing epoch/prefix and creates no baseline or
history. Port downgrade refuses while dependent enrollment, staff or Journal capture functions
remain installed. Used enrollment custody has its own downgrade refusal. Trusted
owner/migrator DDL remains an administrative boundary: bypass/import/partial
restore cannot certify an intact epoch. Coordinated restore must preserve every
installed owner source, the shared counter and all installed marker tables.
There is no automatic reseed, repair, cleanup, source session or activation.

The [enrollment owner contract](../../Contingent/docs/enrollment-capture.md)
specifies its exact registration, counter-first prelocks, metadata and exclusions.
The additive staff registration in migration `2026_11_07_050000` also accepts
`idt_school_staff`, through the same INVOKER and owner-trigger boundary. Contingent
owns its [staff invalidation contract](../../Contingent/docs/staff-capture.md),
six-column institution-only markers and registrations. All existing participants
share the original epoch/cursor and global ordinals. Staff registration removal
refuses while staff capture is installed; the port refuses either dependent owner
capture. Restore includes staff source and custody as well as enrollment.
Baseline and coverage remain unknown. Government's independent authority epoch,
report processing/disclosure policy and publication custody remain separate.

Journal migration `2026_11_07_080000` owns attendance/mark registrations and
institution-only marker custody through the additive SchoolOrg allowlist in
`2026_11_07_070000`. The [Journal contract](../../Journal/docs/reporting-capture.md)
records Q1's approved SQL-only qualification boundary, writer prelocks and
configured foreign-path rollback limits. SchoolOrg reads/writes no Journal
business or marker rows and acquires no dependency on Journal PHP. Journal
registration removal refuses while its capture function is installed; the older
staff allowlist preserves Journal during staff removal/reinstallation. Restore
includes both Journal sources and marker custody. There is no Journal historical
baseline, closure, source session or report grant from this extension.

The additive `2026_11_07_090000` allowlist registers Journal's GIA admission/result
relations. Journal owns the [GIA custody and SQL-only contract](../../Journal/docs/gia-reporting-capture.md)
in migration `2026_11_07_100000`. Original port reinstallation and the older
staff/Journal registration up/down paths preserve installed GIA participation.
GIA registration refuses removal while its dependent capture is installed;
shared port removal also refuses GIA. Restore includes both GIA sources and
their separate seven-column marker custody. No SchoolOrg dependency on Journal
PHP, business-row access, report authority or historical baseline is added.

Verification: `ReportingCaptureCutTest`, existing `RegistryCaptureCutTest`,
PG16 `EnrollmentCaptureOwnerTest`, existing registry/academic/census regressions
and affected enrollment/Analytics/Government consumers. The retained
[verification manifest](../../Contingent/docs/evidence/enrollment-capture/verification.json)
records commands, failures, successful case selection, exact counts and hashes.
Synthetic accounts/roles prove local mechanics, not production authority.

The additive `2026_11_07_110000` registration accepts Contingent's
`idt_education_documents`. Contingent owns its
[document registration and custody](../../Contingent/docs/education-document-capture.md)
in `2026_11_07_120000`. Original port and older staff/Journal/GIA allowlist
reinstallation/removal preserve installed document participation. Document
registration refuses removal while its capture function is installed; the
shared port refuses any installed dependent, including documents. SchoolOrg
accesses only relation metadata for registration and never document source or
marker rows. Coordinated restore includes documents and their six-column
institution-only custody. The existing epoch/prefix and unknown baseline remain;
D1 capture is separate from D5 annual publication and Government authority.
