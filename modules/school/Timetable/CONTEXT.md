# Timetable — паспорт модуля

**Registry:** `Timetable` · `timetable` · `Timetable\` · `modules/school/Timetable/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`

## Назначение

Weekly schedule, substitutions, moves, shift rules and materialization into lesson sessions.

## Термины

- Schedule slot is a planned time/resource assignment.
- Lesson window is the effective read model after substitutions and moves.

## Данные

Owns `sch_*` tables.

## Публичные порты

`modules/school/Timetable/src/Contracts/`; key ports: `TimetableWriter`,
`LessonWindowReader`, `ScheduleSlots` and session materialization DTOs.

## Зависимости

Uses Platform, Identity and SchoolOrg Contracts.

## Инварианты

- Teacher, student and room overlap rules are checked on effective time.
- Schedule changes use the single Timetable write facade.

## Точки входа

`modules/school/Timetable/src/TimetableServiceProvider.php`, timetable writers/readers
and materialization jobs.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Timetable`.
