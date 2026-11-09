# Contingent — паспорт модуля

**Registry:** `Contingent` · `contingent` · `Contingent\` · `modules/school/Contingent/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Files`

## Purpose

School/staff/student memberships, enrollments, transfers, leaves, promotion,
expulsion, class movement and staff verification.

## Ubiquitous language

- School enrollment and class enrollment are separate grains.
- Transfer is an explicit state transition with one owning write path.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- At most one active school episode per student and compatible active class enrollment.
- Transition effects are tenant-scoped and transactional.
- Upstream consumers receive versioned events/ports, not table access.

### Crisis fact boundary

The existing native recipient reader is `Contracts/CrisisStakeholderReader`.
`school.crisis_stakeholder_reader.recipient_user_ids` confines its subject to
current enrollment in the explicit school before resolving parents or staff.
It returns opaque IDs only. Legal relationships use the existing Identity
parent client; an unanswered lookup stays unavailable. No peer availability
flag substitutes for that read, and optional AI is not a dependency.

## Owned data

Owns the registry-listed `idt_*` contingent tables and `org_class_transfers`.
This includes `idt_staff_sanctions`, `idt_sanction_projection_source`,
`idt_sanction_projection_runs`, `idt_sanction_projection_records` and
`idt_reporting_source_observations`. Moderation retains ownership of its source
sanctions; these Contingent tables hold local observations and projections.

Таблицы (owns_tables карточки модуля): `idt_document_capture_changes`, `idt_education_documents`, `idt_enrollment_capture_changes`, `idt_enrollment_leaves`, `idt_enrollment_orders`, `idt_promotion_facts`, `idt_reporting_source_observations`, `idt_sanction_projection_records`, `idt_sanction_projection_runs`, `idt_sanction_projection_source`, `idt_school_enrollments`, `idt_school_staff`, `idt_staff_capture_changes`, `idt_staff_sanctions`, `idt_staff_verifications`, `idt_student_enrollments`, `idt_student_expulsions`, `idt_student_transfers`, `org_class_transfers`.

<!-- generated:contracts -->
## Public commands

- `school.enrollment.activate`

## Public queries

- `school.actor_context.resolve`
- `school.audience.resolve`
- `school.enrollment.verify`

## Published events

- `contingent.class_enrollment.reassigned`
- `contingent.class_group_membership.changed`
- `contingent.education_form.changed`
- `contingent.enrollment.activated`
- `contingent.leave.granted`
- `contingent.leave.returned`
- `contingent.promotion.applied`
- `contingent.school_enrollment.closed`
- `contingent.school_enrollment.opened`
- `contingent.staff_verification.resolved`
- `contingent.transfer.completed`

## Consumed contracts

- `files.attach_file.attach` (`files`): `Contingent\Application\Ports\Files\AttachFile::attach`
- `files.replace_attachments.replace` (`files`): `Contingent\Application\Ports\Files\ReplaceAttachments::replace`
- `identity.guardianship.read` (`identity`): `Contingent\Application\Ports\Identity\ParentRelationshipReader::childrenAmong`
- `identity.guardianship.read` (`identity`): `Contingent\Application\Ports\Identity\ParentRelationshipReader::linksParentToStudent`
- `identity.guardianship.read` (`identity`): `Contingent\Application\Ports\Identity\ParentRelationshipReader::parentsForStudents`
- `identity.guardianship.read` (`identity`): `Contingent\Application\Ports\Identity\ParentRelationshipReader::studentIdsForParent`
- `identity.principal.resolve` (`identity`): `Contingent\Application\Ports\Identity\AccountReader::isPlatformAdministrator`
- `identity.principal.resolve` (`identity`): `Contingent\Application\Ports\Identity\CanonicalAccountResolver::historyIds`
- `moderation.prescreen.request` (`moderation`): `Contingent\Contracts\PrescreenPort::start`
- `moderation.sanctions.changes` (`moderation`): `Contingent\Application\Ports\Moderation\SanctionProjectionSource::changes`
- `moderation.sanctions.check` (`moderation`): `Contingent\Contracts\SanctionGate::permitsFastTrack`
- `moderation.sanctions.check` (`moderation`): `Contingent\Contracts\TeachingSanctionReader::hasNoActiveTeachingSanction`
- `moderation.sanctions.platform_changes` (`moderation`): `Contingent\Application\Ports\Moderation\SanctionProjectionSource::changes`
- `moderation.sanctions.platform_snapshot` (`moderation`): `Contingent\Application\Ports\Moderation\SanctionProjectionSource::snapshot`
- `moderation.sanctions.snapshot` (`moderation`): `Contingent\Application\Ports\Moderation\SanctionProjectionSource::snapshot`
- `notifications.intents.submit` (`notifications`): `Contingent\Contracts\TransferNotifier::notifyRecipients`
- `platform.settings.snapshot_v2` (`platform`): `Contingent\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform, Identity, SchoolOrg and Files Contracts. Notifications implements the
exact `TransferNotifier` reverse port without a general reverse module edge.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

### Autonomous membership command durability

The four bound platform-ban membership commands accept the authenticated
Moderation service and their existing platform/per-school scope. They do not
resolve an end-user principal or accept payload authority flags. Credentials and
operation allowlists are checked before every replay; the local callback checks
the service/scope again under the command lock. Each writer runs in a savepoint
inside the SchoolOrg outcome transaction, including terminal-error rollback.
No foreign-owner IO is part of these writers; ambient commands are refused.

The existing restore-all writer retains its platform tenant predicate, so it
does not restore school rows. Command durability retains that behavior, including its outcome;
a change to restoration policy is outside this durability repair. Per-school
restoration, activation flags, fired dates and unrelated users remain unchanged.
No new membership audit/outbox event or unbound enrollment endpoint is introduced.
Run `php tools/bin/test school SchoolCommandRuntimeTest`.

## Entry points

**Публичные порты.** `modules/school/Contingent/src/Contracts/`; key ports: `EnrollmentService`,
`TransferProcess`, `TransferNotifier`, transition processes and school/student readers.
`ClassRosterIntervalsReader` enumerates retained dated class participation with exact current
context/rowset revision. It includes departed students, validates school episode coverage and
historical overlaps, and always reports partial history with unknown opening baseline/frontier.
The trusted SchoolOrg `AttendanceRosterReadAdmission` defaults unavailable before any sensitive
source SQL; positive owning tests use an explicit fixture. It does not grant report permissions.

**Точки входа.** `modules/school/Contingent/src/ContingentServiceProvider.php`, enrollment/transition
application services, detectors and event publication.

## Tests

Run `tools/bin/suite school Contingent <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Contingent --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `ClassRosterIntervalsTest` / `ClassRosterIntervalsReaderTest`, `TransferProcessTest`, and capture change projections (`idt_enrollment_capture_changes`, `idt_staff_capture_changes`, `idt_document_capture_changes`).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

[Retained interval source and its limits](../../../docs/03_Dev/design/27_CONTINGENT_CLASS_TERM_ROSTER_INTERVALS.md):
current projection equality is not a monotonic frontier, historical baseline or concurrent
approval fence. Production report-specific authority/policy and historical closure remain missing.
