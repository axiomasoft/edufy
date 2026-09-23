# P16.2 verification

| Check | Result |
| --- | --- |
| `php scripts/test-artisan.php --compact tests/Feature/Timetable` | PASS — 48 tests, 100 assertions |
| `php tests/Feature/Timetable/Invariants/concurrency.php` | PASS — one worker created, one rejected, one row persisted |
| `vendor/bin/pint --test --format=json` on changed PHP paths | PASS |
| `git diff --check` | PASS |
| `bash scripts/check-carry-forward.sh` | PASS — no canonical files missing |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | inherited global RED — 118 violations |
| `vendor/bin/phpstan analyse --no-progress --error-format=json` | inherited global RED — 1,952 file errors |

Acceptance reconciliation on 2026-09-15 repeated the isolated Timetable suite on
`edufy_test`: PASS — 48 tests, 100 assertions. Product repair is committed as
`1cc987660885c0e31cc28f52a8ba987545ca8f78` (`fix(timetable): make substitutions atomic`);
the current plan-run is `ae7ad04abd58ea4dc49c75b8bbd6dd7ccc08a0615d8f13cb7511d40948cde5fd`.

`TimetableWriter` no longer exposes Eloquent models: its public port accepts input DTOs and
returns IDs. The six `Timetable.Contracts -> Timetable.Domain.Models` Deptrac violations have
been removed (the global count fell from 124 to 118). No PHPStan or Deptrac baseline,
suppression, allowlist, or configuration was changed.

The implementation validates substitution clones under one transaction and school advisory
lock, closes the original grid on the preceding inclusive day, and evaluates effective-day
conflicts after cancellation, substitution, room override, moved, and added one-off changes.
Regressions cover future substitution, rollback on conflict, substituted-teacher collision,
cancellation freeing a room, added/added and moved/moved conflicts, and the school-date clock.
