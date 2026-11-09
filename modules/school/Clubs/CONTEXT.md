# Clubs — паспорт модуля

**Registry:** `Clubs` · `clubs` · `Clubs\` · `modules/school/Clubs/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Journal`, `Social`, `Files`

## Purpose

School clubs, vetted leaders, memberships, schedules, sessions and attendance.

## Ubiquitous language

- Club membership is a first-class lifecycle independent from class enrollment.
- Vetted leadership derives from approved staff membership and verification.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Membership close/open intervals do not overlap.
- Leaders require vetted active staff membership.
- Club scheduling respects lesson overlap and school scope.

### Visibility (D21)

`school.visibility.check` is one operation owned by SchoolOrg; Clubs registers the exact object type
`Clubs\Domain\Models\ClubStaffVerification` (`ClubVisibilityHandler`). `revision` is the persisted
`org_club_staff_verifications.revision`: baseline 1, advanced by database triggers on every change of the row and on a
change of the linked `org_club_staff` user or school (migration `2026_10_21_100000_add_revision_to_org_club_staff_verifications`).
Rights are re-evaluated on every call by purpose: view/download = applicant or reviewer, attach/replace = applicant only,
publish and unknown purposes = denied; a school scope sees only that school, the platform scope only platform clubs.

## Owned data

Owns registry-listed `org_club*` tables including staff verification.

Таблицы (owns_tables карточки модуля): `org_club_attendance`, `org_club_members`, `org_club_schedules`, `org_club_sessions`, `org_club_staff`, `org_club_staff_verifications`, `org_clubs`.

<!-- generated:contracts -->
## Public commands

- `school.club_membership.change`

## Public queries

- `school.club_membership.read`

## Published events

- `clubs.attendance.recorded`
- `clubs.membership.changed`
- `clubs.sessions.materialized`
- `clubs.staff_verification.resolved`
- `clubs.staff_verification.updated`

## Consumed contracts

- `files.replace_attachments.replace` (`files`): `Clubs\Application\Ports\Files\ReplaceAttachments::replace`
- `identity.global_grants.evaluate` (`identity`): `Clubs\Application\Ports\Identity\PlatformModerationReader::canReviewClubVetting`
- `identity.global_grants.holders` (`identity`): `Clubs\Application\Ports\Identity\PlatformModerationReader::actorIdsForClubVetting`
- `identity.guardianship.read` (`identity`): `Clubs\Application\Ports\Identity\ParentRelationshipReader::childrenAmong`
- `identity.guardianship.read` (`identity`): `Clubs\Application\Ports\Identity\ParentRelationshipReader::parentsForStudents`
- `identity.principal.resolve` (`identity`): `Clubs\Application\Ports\Identity\StudentAgeReader::isMinor`
- `platform.lifecycle_school_directory.read` (`platform`): `Clubs\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.settings.snapshot_v2` (`platform`): `Clubs\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses only registry-declared Contracts; Journal is read through typed lesson ports.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/school/Clubs/src/Contracts/`; key ports: `ClubMembershipService`,
`ClubScheduleWriter`, `ClubAttendanceWriter`, `ClubVettingProcess`.

**Точки входа.** `modules/school/Clubs/src/ClubsServiceProvider.php`, membership/vetting processes,
session materialization and attendance writers.

## Tests

Run `tools/bin/suite school Clubs <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Clubs --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
