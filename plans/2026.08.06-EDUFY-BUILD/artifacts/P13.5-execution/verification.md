# P13.5 execution verification

**Item:** P13.5 — WD-3 invariants 80–84, gov retention/erasure, B-GOV acceptance  
**Date:** 2026-09-21  
**Product commit:** `30da669776ae536251050b0f5a1b4a8ded2ad3b9` (uncommitted working tree — lifecycle + invariant layer)

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/Government/Invariants"` | 17 passed |
| `make test ARGS="tests/Feature/Government/GovernmentAcceptanceTest.php"` | 1 passed |
| `make test ARGS="tests/Arch/DataLifecycleCoverageTest.php"` | 6 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

**Seed (Government bundle):** `1789992955` · **DB:** `edufy_test`

## Invariant coverage

| Inv | Status | Negative ritual |
|:--|:--|:--|
| 80 | GREEN — `GovernmentPerimeterModelList` + gov module scan | deliberate `KnowledgeMapEntry` reference in sample source |
| 81 | GREEN — `GovPermissionCatalog` ⊆ view/export | forged `.mutate` permission key |
| 82 | GREEN — column allowlists + suppressor k/secondary | `secondarySuppressionEnabled: false` differencing |
| 83 | GREEN — `ChangeSchoolJurisdiction` + write guard | direct denorm update + bare `assertAllowed()` |
| 84 | GREEN — `JurisdictionFilter` strict join | `strictInnerJoin = false` relaxed join |

## Lifecycle (D53)

- `MinistryStaff` — `#[PersonalData(subject: user_id)]`, `MinistryStaffRetentionHandler`, key `gov.ministry_staff_retention_days` (default **0**)
- `GovMinistrySchoolStatsDaily`, `GovSchoolContingentSnapshot` — `GovShowcaseLifecycleVerdict` (explicit **retain**, not personal data)

## D250 (applied)

- **#1** Owner facts: jurisdiction/history via `SchoolMinistryHistory` + `JurisdictionFilter`, not denorm alone  
- **#3** Jurisdiction transfer atomicity reused from P13.2 tests  
- **#5** Targeted Government family + `DataLifecycleCoverageTest`  
- **#6** This artifact + exact commands/seed

## Canon gaps (explicit, not closed here)

- **Inv. 82:** порог подавления k не в теле канон-инварианта — правка **P0.11** (механизм в коде: `AggregateSuppressor` + settings `gov.aggregate_suppression_k*`)  
- **Inv. 80:** enforcement-реестр описывает префиксный периметр — реализация **списком моделей** (`GovernmentPerimeterModelList`, D101/D140); правка реестра — **P0.11/P0.15**

## Next

**Next:** run-items: task:plan-close 2026.08.06-EDUFY-BUILD P13.5 (after product commit) · then P13.10 full-suite gate
