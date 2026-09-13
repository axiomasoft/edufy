# P3.4 validation report

Completed on 2026-09-13 for `P3.4`.

- `make test-preflight` — green: Docker services healthy and `edufy_test` reachable.
- `make test ARGS="tests/Feature/Timetable/Invariants tests/Feature/Timetable/TimetableWriterTest.php tests/Feature/Timetable/Materialization/MaterializationTest.php"` — green: 37 passed, 83 assertions.
- `docker compose --env-file .env --env-file .env.docker exec app php tests/Feature/Timetable/Invariants/concurrency.php` — green: two distinct PostgreSQL connections reached the advisory-lock barrier; one write created and the concurrent conflicting write was rejected; one row persisted.
- Pint on changed Timetable PHP and invariant tests — green.
- `bash scripts/check-carry-forward.sh` — green: no canonical file missing (pre-existing changed/moved baseline reported by the script).
- `git diff --check` — green.

Negative validation ritual: temporarily changed the interval predicate to require equal start/end times, then ran the Inv13 teacher-overlap test. It failed because no conflict was returned; the correct strict interval-overlap predicate was restored and Inv13 was rerun green.

Implementation commits: `b84bc0f` and `aad176f`.
