# SchoolOrg — паспорт модуля

**Registry:** `SchoolOrg` · `schoolorg` · `SchoolOrg\` · `modules/school/SchoolOrg/src/`

**Registry dependencies:** `Platform`, `Identity`

## Purpose

School organization core: schools, buildings, rooms, classes, groups, academic
years/terms, calendars, subjects and homeroom structure.

The S.1 designed extension assigns the three internal school processes to this
context: class term report, student characterization and parent meeting preparation.
The ownership contract does not implement their document/approval workflow or grant access.

## Ubiquitous language

- School is the tenant organization; class and group are academic structures inside it.
- Academic period is a school-owned calendar boundary used by schedules and journals.
- School process is an organizational case for one class term report, one student's
  characterization or one parent meeting, with an initiator, responsible staff and a defined result.
- Process template is an approved, versioned description of one of those three results
  and its required information; it is distinct from an educational content template.
- Process work item is assigned school work with an expected result and deadline;
  completing it does not imply document approval or an external action.
- School-approved internal document is a specific document version approved by the
  authorized school approver for its subject, purpose and audience. It is distinct
  from an author's report, a ministry report and primary educational facts.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Organizational records are school-scoped.
- Foreign modules use typed readers/writers rather than SchoolOrg models.
- Registry exceptions override table-name prefixes.

### Membership boundary

School serves the existing Contingent membership reader through four
`school.school_membership_reader.*` HTTP queries. The directory is a platform
selector; facts and staff lists require the explicit school tenant. Identity
parent links remain owner facts, scripted explicitly in component tests.
Run scoped tests with `php tools/bin/test school SchoolMembershipWireTest`.

The existing MembershipPermissionReader also serves
`school.school_permission_reader.role_for/actor_ids_for`. These school-scoped
queries return current granting role or staff IDs using the existing semantic
permissions. They do not authenticate the caller's end user or authorize a new
protected effect by themselves. The acting owner must validate its principal.

## Owned data

Owns the registry-listed `org_*` core tables, `edu_disciplines` and
`idt_class_subjects`; Clubs and Government exceptions remain foreign-owned.
This includes `org_school_census_generation`, the `org_school_census_bump` and
`org_school_census_custody` functions, the `org_school_census_mutation` trigger on
`org_schools`, and the `org_school_census_custody` / `org_school_census_truncate`
triggers on the generation table. Their ownership is source-declared from
`2026_10_28_030000_create_org_school_census_generation.php`; it does not assert
installation or grant clients direct SQL access.

Таблицы (owns_tables карточки модуля): `edu_disciplines`, `idt_class_subjects`, `org_academic_years`, `org_attendance_report_audits`, `org_attendance_report_subject_maps`, `org_attendance_report_versions`, `org_attendance_reports`, `org_buildings`, `org_calendar_days`, `org_class_groups`, `org_classes`, `org_process_audits`, `org_process_instances`, `org_process_reminders`, `org_process_versions`, `org_process_work_items`, `org_public_school_card_commands`, `org_public_school_card_journal`, `org_public_school_cards`, `org_report_assignments`, `org_report_command_outcomes`, `org_rooms`, `org_school_census_generation`, `org_school_networks`, `org_school_types`, `org_schools`, `org_terms`.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `school.structure.read`
- `school.tenants.census`
- `school.tenants.read`
- `school.visibility.check`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `government.territories.read` (`government`): `SchoolOrg\Application\Ports\Government\TerritoryReader::activePair`
- `identity.global_grants.evaluate` (`identity`): `SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer::assertAllowed`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform tenancy/settings and Identity authority.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

### Local command outcomes

The shared School wire kernel uses the accepted PostgreSQL registry over
`org_wire_commands`. Only the four existing Contingent membership commands
are bound mutations. The namespace is authenticated caller + operation UUID;
the canonical input hash and service authority binding protect replay. Outcomes
and local membership SQL commit together. Terminal outcomes are immutable,
retained for at least seven days, and never automatically deleted; downgrade
refuses any retained row, including pending custody. The four endpoints do not
introduce a pending protocol. Queries and unbound catalog commands gain no
implementation from the registry. DDL proof uses a separate application class:
`php tools/bin/test school SchoolCommandMigrationTest`.

## Entry points

**Публичные порты.** `modules/school/SchoolOrg/src/Contracts/`; key readers include `SchoolReader`,
`SchoolClassReader`, `ScheduleSource`, `ClassTeachingReader` and `TerritoryReader`.
`ClassTermContextReader` returns exact current class/year/org_term metadata and applicable
calendar rows in one PostgreSQL repeatable-read snapshot. Its content revision supports fresh
exact comparison; it is not a historical frontier, report permission or concurrent effect fence.
`AttendanceReportContextDrafts` consumes it internally, preserving selected intent separately;
whole report context stays partial and diagnostic preview nonconfirmable.
`AttendanceReportRosterDrafts` consumes Contingent Contracts through the existing module boundary,
checks exact context binding and copies only the partial source envelope. Student IDs and individual
intervals stay out of the draft. `AttendanceRosterReadAdmission` defaults unavailable; existing
Contingent roles/body refs do not authorize this sensitive source read.
The owner HTTP query `school.tenants.census` pages the school directory with a
generation-bound proof. A census proof does not authorize lifecycle effects.

**Точки входа.** `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`, school onboarding,
calendar/schedule sources and organization readers.

## Tests

Run `tools/bin/suite school SchoolOrg <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module SchoolOrg --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `ClassTermContextTest` / `ClassTermContextReaderTest`, `AttendanceReportDraftTest`, `AttendanceReportRosterTest` / `AttendanceReportRosterConsumerTest`, and `school.tenants.census` wire query.

## ADRs

[ADR-009: internal school processes](../../../docs/03_Dev/ADR/ADR-009_school_process_ownership.md)
chooses this existing context for the S.1 extension. The
[process contract](../../../docs/03_Dev/design/23_SCHOOL_PROCESS_OWNERSHIP.md)
records existing writers and future process boundaries. The completed T.1
[class/term attendance contract](../../../docs/03_Dev/design/24_CLASS_TERM_ATTENDANCE_REPORT.md)
defines template/schema, sources, exact preview/local approval and separate Files export.
The [T.2-A pure native draft core](../../../docs/03_Dev/design/25_CLASS_TERM_ATTENDANCE_DRAFT_CORE.md)
now implements packaged schema/template validation, candidate revisions and nonconfirmable preview.
The [current context snapshot](../../../docs/03_Dev/design/26_SCHOOLORG_CLASS_TERM_CONTEXT_SNAPSHOT.md)
adds actual owner metadata reads and the native diagnostic consumer, with separate unit/PG16 evidence.
Report permissions/admission, policy-backed storage, historical source closure and runtime delivery remain open.

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28

### T.2 retained class/org_term session inventory

[Owning contract/revision/authority limits](../../../docs/03_Dev/design/28_JOURNAL_CLASS_TERM_SESSION_INVENTORY.md).
SchoolOrg local ClassTermSessionInventoryReader/DTO → Journal owning adapter/binding;
SchoolOrg ClassTermTeachingReader owns current structural group/teaching dependencies.
Separate AttendanceSessionReadAdmission defaults unavailable, independent of roster admission.
Actual native AttendanceReportSessionDrafts binds envelope only; inventory partial, no counts/closure.
Scoped commands: `tools/bin/suite school Journal unit --filter=ClassTermSessionInventoryTest`,
`tools/bin/suite school SchoolOrg unit --filter=AttendanceReportSessionTest`,
`tools/bin/suite school Journal application --filter='ClassTermSessionInventoryReaderTest|AttendanceReportSessionConsumerTest'`.
Positive SessionAdmissionFixture is explicit, not production report authority qualification.

### I01 retained dated group membership intervals

`ClassTermGroupMembershipIntervalsReader` resolves to the SchoolOrg owning adapter.
It reads retained `[joined_at,left_at)` episodes for selected-class and school/year
cross-class candidate groups, including inactive groups, in one top-level PostgreSQL
repeatable-read/read-only snapshot with the exact teaching projection. It freshly
compares optional membership/teaching revisions and brackets dependency checks.
This is equality across snapshots, not an atomic cross-source fence or ABA proof.
The shared internal teaching collector preserves the existing session reader's
projection and admission; membership has its own independent
`AttendanceGroupMembershipReadAdmission`, unavailable by default, checked before
sensitive SQL and before disclosure outside transactions.

Per the I01 owner answers, overlap ambiguity is per student/group only; distinct
groups remain candidates, including matching kinds and classless streams. No
roster intersection, exclusivity or obligation policy is inferred. Exact retained
dates, row identities and correction/deletion-sensitive projection revisions stay
in the transient DTO. Observation times are separate from content revisions.

`AttendanceReportGroupMembershipDrafts` is the actual native consumer. Its document
uses the existing `sources.context` slot with a composite context/teaching/membership
revision and envelope only; individual student/membership/group/teaching IDs stay
outside the document. Frozen v1 schema/template bytes are preserved. Empty and
nonempty results remain partial, checkpoint null, counts null, preview nonconfirmable.
Verified opening baselines/frontiers, historical teaching/calendar applicability,
complete opportunities/attendance, production authority/policy, persistence,
approval and Files delivery remain open.

Scoped tests: `tools/bin/suite school SchoolOrg unit --filter=ClassTermGroupMembershipIntervalsTest`,
`tools/bin/suite school SchoolOrg unit --filter=AttendanceReportGroupMembershipTest`,
and the same two class filters in `application`. The shared teaching collector
also affects Journal application `ClassTermSessionInventoryReaderTest` and
`AttendanceReportSessionConsumerTest`. Positive admission and canonical Identity
references in these tests are explicit synthetic fixtures, not production grants.

### P03 report governance, school processes and public school card owner

`AttendanceReportGovernanceService` (`I06`, `I07`, `I08`), `SchoolReportProcessService` (`I16`),
`StudentCharacteristicProcessService` (`I17`), `ParentMeetingProcessService` (`I17`), and
`PublicSchoolCardService` (`I25`) implement the owning domain mechanics behind fail-closed
default `Unavailable*` ports (`ReportAuthorityPort`, `ReportPolicyPort`, `SchoolProcessAuthorityPort`,
`SchoolProcessPolicyPort`, `SchoolProcessNotificationPort`, `PublicCardAuthorityPort`).
All positive PG16 tests use explicitly labelled `Synthetic*` test witnesses under `tests/Support/`.
