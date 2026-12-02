# Timetable — паспорт модуля

**Registry:** `Timetable` · `timetable` · `Timetable\` · `modules/school/Timetable/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`

## Purpose

Weekly schedule, substitutions, moves, shift rules and materialization into lesson sessions.

## Ubiquitous language

- Schedule slot is a planned time/resource assignment.
- Lesson window is the effective read model after substitutions and moves.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Teacher, student and room overlap rules are checked on effective time.
- Schedule changes use the single Timetable write facade.

## Owned data

Owns `sch_*` tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

—

нет данных на 2026-10-28

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `platform.settings.snapshot_v2` (`platform`): `Timetable\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform, Identity and SchoolOrg Contracts. Contingent supplies the active class roster used to detect student timetable conflicts.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/school/Timetable/src/Contracts/`; key ports: `TimetableWriter`,
`LessonWindowReader`, `ScheduleSlots` and session materialization DTOs.

**Точки входа.** `modules/school/Timetable/src/TimetableServiceProvider.php`, timetable writers/readers
and materialization jobs.

## Tests

Run `tools/bin/suite school Timetable <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Timetable --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
