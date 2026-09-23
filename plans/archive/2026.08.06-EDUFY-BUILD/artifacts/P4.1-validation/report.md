# P4.1 validation report

## Result

GREEN — journal schema and the minimal assignment carrier are migrated, reversible,
tenant-scoped, and covered by real PostgreSQL checks.

## Evidence

| Carrier | Result |
|---|---|
| `make test-preflight` | GREEN: app, PostgreSQL and Redis healthy; `edufy_test` reachable. |
| `migrate:fresh --force` | GREEN: all ten P4.1 migrations apply in FK order. |
| `migrate:fresh → migrate:rollback --force` | GREEN: P4.1 rolls back in reverse dependency order, including both deferred FKs; the pre-existing `AuditedContingentReadTest` teardown passes again. |
| Platform scale seed | GREEN: `Journal\\Database\\Seeders\\GradeScalePresetSeeder` run twice; 7 platform (`school_id IS NULL`) presets remain. |
| `JournalSchemaTest` | GREEN: 5 tests / 23 assertions for eight carriers, primary indexes, deferred FKs, two PostgreSQL partial-unique constraints, platform seed, and A/B tenant scope. |
| Tenant scope coverage | GREEN: 1 test / 60 assertions. |
| Full regression | GREEN: `make test ARGS="--compact"` — 125 tests / 926 assertions. |
| Static/style | GREEN: `php -l` on Journal and Journal feature PHP; Pint `--test` on 46 files; `git diff --check`. |
| Carry-forward | GREEN: `bash scripts/check-carry-forward.sh`; no canonical file is missing. |

## Notes

- `make test-artisan` cannot preserve namespace backslashes in the `--class` argument; the direct
  container Laravel invocation is used for the seed check above.
- No changes were made to the structure of `jrn_class_sessions`. P4.1 adds only child FKs and their
  corresponding reversible P4.1 migration steps.
