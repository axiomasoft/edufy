# P13.1 verification

## Commands

| Command | Result |
|---|---|
| `php artisan migrate --pretend` | OK (8 Government migrations, no forward-reference errors) |
| `make test ARGS="tests/Feature/Government/GovernmentSchemaTest.php"` | **7 passed** |
| `make test ARGS="tests/Feature/Government/RegionResolutionLevelTest.php"` | **3 passed** |
| `make test ARGS="tests/Arch/TenantScopeCoverageTest.php"` | **1 passed** |
| `git diff --stat -- '*KbResolver*'` | empty (D132) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Debt closure

| Debt | Closure |
|---|---|
| **D25** | `org_schools.ministry_id` additive migration; `region_id` reused from P5.4 |
| **D132** | `set_scope_levels.key=region` activated via `2026_09_19_130180_register_region_resolution_level.php`; `KbResolver` untouched |

## Schema carriers (6 + mutual FK + schools column)

- `org_ministries`, ALTER `org_regions.ministry_id → org_ministries`
- `org_school_ministry_history` (gist exclusion + open-row unique)
- `idt_ministry_staff`, `gov_ministry_school_stats_daily` (+ `gov_stats_k_anonymity`), `gov_school_contingent_snapshots`
- Models/factories in `Modules/Government`; gov vitrines explicitly without `BelongsToSchool`

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P13.2
