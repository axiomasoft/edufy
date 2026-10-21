# Clubs — паспорт модуля

**Registry:** `Clubs` · `clubs` · `Clubs\` · `modules/academy/Clubs/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Journal`, `Social`, `Files`

## Назначение

School clubs, vetted leaders, memberships, schedules, sessions and attendance.

## Термины

- Club membership is a first-class lifecycle independent from class enrollment.
- Vetted leadership derives from approved staff membership and verification.

## Данные

Owns registry-listed `org_club*` tables including staff verification.

## Публичные порты

`modules/academy/Clubs/src/Contracts/`; key ports: `ClubMembershipService`,
`ClubScheduleWriter`, `ClubAttendanceWriter`, `ClubVettingProcess`.

## Зависимости

Uses only registry-declared Contracts; Journal is read through typed lesson ports.

## Инварианты

- Membership close/open intervals do not overlap.
- Leaders require vetted active staff membership.
- Club scheduling respects lesson overlap and school scope.

## Точки входа

`modules/academy/Clubs/src/ClubsServiceProvider.php`, membership/vetting processes,
session materialization and attendance writers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Clubs`; Clubs-owned cross-cutting
contract tests appear once in its manifest.
