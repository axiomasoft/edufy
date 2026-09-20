# P13.3 verification

## Commands

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Government/MinistryDashboardTest.php tests/Feature/Government/AggregateSuppressionTest.php` | **7 passed** |
| `grep -rnE '\b5\b' Modules/Government/src/Domain/Showcase/Services/AggregateSuppressor.php` | **0** |
| `grep -rniE '996|роскомнадзор требует' Modules/Government/src` | **0** |
| `bash scripts/check-carry-forward.sh` | **GREEN** |

## Scope delivered

- `GovSourceRegistry`, `GovColumnAllowlist`, `MinistryDashboardBuilder`, `JurisdictionFilter`, `AggregateSuppressor`
- `RebuildMinistryStatsDailyJob`, `RecalculateOnJurisdictionChange` + `gov.recalculate_ministry_stats` handler
- Settings: `gov.aggregate_suppression_k` + platform floor `gov.aggregate_suppression_k_floor`
- Migration: `students_active_by_class` jsonb + nullable `students_active_count`
- Fix: `MinistryJurisdictionEvaluator` filters by `school_id`

## Negative ritual (design)

- Secondary suppression off: `AggregateSuppressionTest::disabling_secondary_suppression_allows_differencing`
- LEFT JOIN / loose jurisdiction: `JurisdictionFilter::$strictInnerJoin = false` breaks ministry boundary (manual probe documented)

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P13.4
