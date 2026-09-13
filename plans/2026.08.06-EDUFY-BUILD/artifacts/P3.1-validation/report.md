# P3.1 validation — 2026-09-13

## Implemented scope

- Created `edu_disciplines`, `org_class_groups`, `org_class_group_members` and
  `idt_class_subjects` in SchoolOrg. `idt_class_subjects` enforces the class/group
  XOR at the PostgreSQL boundary; `scale_id` remains nullable without an FK for P4.
- Added tenant-scoped models and factories, the `class_subject` setting scope, and
  `ClassSubjectStudentReader`. SchoolOrg resolves its own teaching recipient and
  delegates active-enrollment filtering to Contingent through `ActiveStudentRoster`.
- D240 records the owner-authorized correction to the P0.8 canonical carrier names
  and sequential P3.1 → P3.2 routing.

## Evidence

| Command | Result |
| --- | --- |
| `make test-preflight` | Test PostgreSQL reachable; database name ends in `_test`. |
| `make test-artisan ARGS="migrate:fresh"` | All migrations, including the four P3.1 migrations, applied. |
| `make test-artisan ARGS="migrate:rollback --step=4"` then `make test-artisan ARGS="migrate"` | All four P3.1 migrations rolled back and reapplied cleanly. |
| `make test ARGS="tests/Feature/Timetable/Prerequisites/ClassSubjectPrerequisitesTest.php"` | 4 passed, 8 assertions: cross-class group roster, XOR both ways, tenancy isolation, discipline self-FK. |
| `make test ARGS="--testsuite=Arch"` | 9 passed, 204 assertions. |
| `bash scripts/check-carry-forward.sh` | GREEN; no canonical source is missing. |
| `php -l` on all P3.1 PHP files and `git diff --check` | Green. |

## Deferred work

`idt_class_subjects.scale_id` deliberately has no foreign key. P4 must add its FK
when `jrn_grade_scales` exists.
