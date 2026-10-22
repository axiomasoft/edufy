# Clubs — паспорт модуля

**Registry:** `Clubs` · `clubs` · `Clubs\` · `modules/school/Clubs/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Journal`, `Social`, `Files`

## Назначение

School clubs, vetted leaders, memberships, schedules, sessions and attendance.

## Термины

- Club membership is a first-class lifecycle independent from class enrollment.
- Vetted leadership derives from approved staff membership and verification.

## Данные

Owns registry-listed `org_club*` tables including staff verification.

## Публичные порты

`modules/school/Clubs/src/Contracts/`; key ports: `ClubMembershipService`,
`ClubScheduleWriter`, `ClubAttendanceWriter`, `ClubVettingProcess`.

## Visibility (D21)

`school.visibility.check` is one operation owned by SchoolOrg; Clubs registers the exact object type
`Clubs\Domain\Models\ClubStaffVerification` (`ClubVisibilityHandler`). `revision` is the persisted
`org_club_staff_verifications.revision`: baseline 1, advanced by database triggers on every change of the row and on a
change of the linked `org_club_staff` user or school (migration `2026_10_21_100000_add_revision_to_org_club_staff_verifications`).
Rights are re-evaluated on every call by purpose: view/download = applicant or reviewer, attach/replace = applicant only,
publish and unknown purposes = denied; a school scope sees only that school, the platform scope only platform clubs.

## Зависимости

Uses only registry-declared Contracts; Journal is read through typed lesson ports.

## Инварианты

- Membership close/open intervals do not overlap.
- Leaders require vetted active staff membership.
- Club scheduling respects lesson overlap and school scope.

## Точки входа

`modules/school/Clubs/src/ClubsServiceProvider.php`, membership/vetting processes,
session materialization and attendance writers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Clubs`; Clubs-owned cross-cutting
contract tests appear once in its manifest.
