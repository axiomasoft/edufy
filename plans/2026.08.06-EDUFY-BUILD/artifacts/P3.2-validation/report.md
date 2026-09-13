# P3.2 validation — 2026-09-13

## Implemented scope

- Added the four canonical `sch_` tables: bell schedules, denormalized periods,
  timetable entries, and lesson changes. The timetable entry schema enforces the
  class/group XOR and records the temporary-substitution teacher and reason.
- Added schedule enums, tenant-scoped models and factories. `Period` verifies its
  redundant school identifier against its parent bell schedule.
- Bound `Timetable\Contracts\TimetableWriter` to the sole entry/change writer.
  It evaluates effective dates in the school timezone and allows substitution
  clones only at or above `sch.absence_short_term_threshold_days`, marking the
  clone with the original teacher and reason.

## Evidence

| Command | Result |
| --- | --- |
| `make test-artisan ARGS="migrate:fresh --force"` | All four P3.2 migrations applied on `edufy_test`. |
| `make test ARGS="--filter=TimetableWriterTest"` | 6 passed, 16 assertions: two bell schedules, period/school consistency, timezone retroactive gate, threshold clone, stream XOR, tenant isolation. |
| `make test ARGS="--testsuite=Arch"` | 9 passed, 212 assertions. |
| `vendor/bin/pint --test Modules/Timetable tests/Feature/Timetable/TimetableWriterTest.php` | Green. |
| `git diff --check` | Green. |
| `bash scripts/check-carry-forward.sh` | GREEN; no canonical source is missing. Existing unrelated changed/moved carriers remain reported by the script. |

## Known boundary

The global Pint run remains red on 35 pre-existing files outside P3.2. The three
P3.2 files it initially identified were formatted and the targeted Pint check is
green.

The shared slot-overlap predicate is intentionally not duplicated in this writer;
P3.4 owns that invariant. The enum catalog is also unchanged as required: P3.2
consumes the canonical values in PHP enums but does not alter the P0 catalog.
