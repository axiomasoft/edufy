# P2.2 validation

- PostgreSQL test lane: full `migrate:fresh` green; full `migrate:rollback` green.
- Physical PostgreSQL indexes confirmed:
  - `idt_enrollments_student_class_active_uniq`: `WHERE (is_active = true)`
  - `idt_enrollments_student_school_active_uniq`: `WHERE (is_active = true)`
  - `idt_school_enrollments_active_uniq`: active/academic-leave predicate.
- `tests/Feature/Identity`, `tests/Feature/Contingent` and `tests/Feature/SchoolOrg`: 9 tests, 38 assertions, green.
- Arch suite: 5 tests, 192 assertions, green.
- Deptrac: 0 violations, 0 uncovered; carry-forward: green; whitespace check: green.
