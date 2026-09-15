# P16.2 verification

Commit: `659fb82` (`fix(timetable): make substitutions atomic`).

| Check | Result |
| --- | --- |
| `php scripts/test-artisan.php --compact tests/Feature/Timetable` | PASS — 46 tests, 98 assertions |
| `vendor/bin/pint --test --format=json` on changed PHP paths | PASS |
| `git diff --check` | PASS |
| `bash scripts/check-carry-forward.sh` | PASS — 156 manifest entries, 0 missing |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | inherited RED — 121 violations, 79 uncovered, 0 tool errors |

The targeted PHPStan run reports 78 Eloquent-model property/type diagnostics in the two
Timetable files (17 writer, 61 predicate); the strict Deptrac run is also pre-existing global
RED. The shared model typing cleanup is owned by P16.13 and global convergence by P16.16; no
PHPStan/Deptrac configuration, baseline, suppression, or allowlist was changed here. The
functional P16.2 acceptance scenarios are green.

The implementation validates a clone under one transaction and school advisory lock, closes the
original grid on the preceding inclusive day, and checks one-day changes against the effective
grid after cancellation, substitution, and room overrides. Regressions cover a future substitution
for an active grid, rollback on conflict, substituted-teacher collision, cancellation freeing a room,
and the fixed school-date test clock.
