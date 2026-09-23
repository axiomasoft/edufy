# P7.4 verification

Date: 2026-09-18

## Green acceptance carriers

- `make test-preflight` — Docker app/pgsql/redis healthy; PDO reached isolated `edufy_test` database.
- `php scripts/test-artisan.php tests/Arch/ClubJournalContractsTest.php tests/Arch/ModuleRegistryConsistencyTest.php tests/Feature/Clubs/Schedule tests/Feature/Clubs/Materialization tests/Feature/Clubs/Attendance tests/Feature/Clubs/Overlap tests/Feature/Clubs/Sessions tests/Feature/Clubs/Schema/ClubsTenancyIsolationTest.php tests/Feature/Journal/Read/StudentLessonReaderTest.php tests/Feature/Timetable/Read/LessonWindowReaderTest.php`
  — 49 passed, 525 assertions.
- `bash scripts/check-carry-forward.sh` — GREEN (канон не потерян).

Inherited global PHPStan/Deptrac suite debt remains owned by P16 (D245); not treated as P7.4 regressions.

## AC evidence

- D248 DAG: Clubs→JournalContracts in module map and Deptrac; Clubs source без `jrn_*`/`sch_*`, Journal Domain Models и Timetable imports.
- Temporal schedule: service overlap rejection + DB `EXCLUDE` apply→rollback→apply + negative overlapping insert.
- Materialization: idempotent double-run snapshot; held/cancelled protected; external club ignores school calendar.
- Sessions: HoldSession/CancelSession leader authorization; ad hoc session overlap enforce blocks insert.
- Attendance: human `marked_by`; unique per session/student; leader + school admin/director matrix; foreign admin/teacher denied.
- Overlap: off/warn/enforce/not_applicable/unavailable matrix via typed Journal read port.
- Read ports: StudentLessonReader + LessonWindowReader tenant guards, complete/empty/not_applicable/unavailable paths, scoped binding A→B→A without context leak.
- Tenancy: school A cannot see school B sessions/attendance.

## Completion notes

Created/updated 49 targeted tests closing Validation gaps from partial execution resume. Product code from 2026-09-15 partial worktree retained; this run added test coverage and closure evidence only where gaps remained.
