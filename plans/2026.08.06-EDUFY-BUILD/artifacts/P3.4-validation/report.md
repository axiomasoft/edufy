# P3.4 validation report

Completed on 2026-09-13 for `P3.4`.

- `make test-preflight` — green: Docker services healthy and `edufy_test` reachable.
- `make test ARGS="tests/Feature/Timetable/Invariants tests/Feature/Timetable/TimetableWriterTest.php tests/Feature/Timetable/Materialization/MaterializationTest.php"` — green: 38 passed, 84 assertions.
- `docker compose --env-file .env --env-file .env.docker exec app php tests/Feature/Timetable/Invariants/concurrency.php` — green: two distinct PostgreSQL connections reached the advisory-lock barrier; one write created and the concurrent conflicting write was rejected; one row persisted.
- Pint on changed Timetable PHP and invariant tests — green.
- `bash scripts/check-carry-forward.sh` — green: no canonical file missing (pre-existing changed/moved baseline reported by the script).
- `git diff --check` — green.

Negative validation ritual on real PostgreSQL: (1) disabled interval comparison — Inv13 failed because no violator was returned; (2) disabled student intersection — Inv14 failed because the expected `ValidationException` was not thrown; (3) disabled room comparison — the enforce branch failed for the same reason; (4) bypassed retroactive validation — the school-timezone test failed. Each temporary mutation was reverted before the final green run.

Implementation commits: `b84bc0f` and `aad176f`.
