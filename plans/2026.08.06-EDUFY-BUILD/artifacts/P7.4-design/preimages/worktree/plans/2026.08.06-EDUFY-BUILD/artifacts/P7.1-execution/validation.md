# P7.1 validation

- `make test-preflight` — GREEN: Docker application and PostgreSQL test database available.
- `php artisan migrate --pretend` in the application container — GREEN: all six `org_club*` migrations render successfully.
- `php scripts/test-artisan.php --testsuite=Feature --filter=ClubsSchema` — GREEN: 4 tests, 22 assertions. Covers the six tables and constraints, platform-or-school visibility, all six explicit nullable-school roots, request-only persistence, duplicate open membership rejection, and blocked direct writes/process transitions.
- `php scripts/test-artisan.php --testsuite=Arch --filter='TenantScopeCoverage|DataLifecycleCoverage'` — GREEN: 5 tests, 231 assertions.
- `vendor/bin/phpstan analyse Modules/Clubs/src --memory-limit=1G` — GREEN: no errors.
- `vendor/bin/pint Modules/Clubs/src tests/Feature/Clubs/Schema/ClubsSchemaTest.php` — GREEN.
- `git diff --check` — GREEN.
- `bash scripts/check-carry-forward.sh` — GREEN: `MISSING 0`.
- `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD` — no P7.1 error. It still reports eight pre-existing errors (P6/P16 write-site closure notes and P16 Status Board) and three plan-wide warnings outside this item.
