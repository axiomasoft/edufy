# P13.3 verification

**Snapshot:** `30da669776ae536251050b0f5a1b4a8ded2ad3b9` (product, shared with P13.2/P13.4 contour)  
**DB:** `edufy_test` (PostgreSQL 16, docker `edufy_pgsql`)  
**Re-run:** 2026-09-21T10:50Z (Cursor plan-run reconciliation, D250)

## Commands

| Command | Exit | Result |
|---|---|---|
| `make -f docker/Makefile test ARGS="tests/Feature/Government/MinistryDashboardTest.php tests/Feature/Government/AggregateSuppressionTest.php"` | 0 | **7 passed** (16 assertions), seed **1789991223** |
| `grep -rnE '\b5\b' Modules/Government/src/Domain/Showcase/Services/AggregateSuppressor.php` | 1 | **0** matches (no k literal) |
| `grep -rniE '996|роскомнадзор требует' Modules/Government/src` | 1 | **0** matches |
| `bash scripts/check-carry-forward.sh` | 0 | GREEN |
| `make -f docker/Makefile composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | 0 | **0 violations**, 0 uncovered |

## D250 matrix (P13.3)

| Rule | Evidence |
|---|---|
| Owner facts / registry-only read path | `GovSourceRegistry` + scenario (e) perimeter rejection |
| Jurisdiction guard (strict join, no denorm) | scenarios (a)(b); `JurisdictionFilter` inner join |
| Suppression floor from settings (`gov.aggregate_suppression_k` + floor) | scenarios (c)(г); no literal `5` in suppressor |
| Honest exit / discovery | 7 passed, process exit **0** |
| Producer wiring (job + jurisdiction subscriber) | scenario (d) idempotent rebuild |

## Scope delivered

- `GovSourceRegistry`, `GovColumnAllowlist`, `MinistryDashboardBuilder`, `JurisdictionFilter`, `AggregateSuppressor`
- `RebuildMinistryStatsDailyJob`, `RecalculateOnJurisdictionChange` + `gov.recalculate_ministry_stats` handler
- Settings: `gov.aggregate_suppression_k` + platform floor `gov.aggregate_suppression_k_floor`
- Migration: `students_active_by_class` jsonb + nullable `students_active_count`
- Fix: `MinistryJurisdictionEvaluator` filters by `school_id`

## Negative ritual (design)

- Secondary suppression off: `AggregateSuppressionTest::disabling_secondary_suppression_allows_differencing`
- LEFT JOIN / loose jurisdiction: `JurisdictionFilter::$strictInnerJoin = false` breaks ministry boundary (manual probe documented)

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P13.5
