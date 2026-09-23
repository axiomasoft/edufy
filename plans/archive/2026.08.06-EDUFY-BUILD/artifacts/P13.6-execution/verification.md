# P13.6 execution verification

**Item:** P13.6 — WD-5 schema: six `mkt_` tables, partial uniques, enum/morph deltas, FK `bil_payments`  
**Date:** 2026-09-21  
**Executor:** Composer 2.5 (D251)

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/Marketplace/MarketplaceSchemaTest.php"` | 8 passed (seed `1789995376`) |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `grep -rc school_id Modules/Marketplace/database/migrations/` | 0 |
| `deptrac analyse --fail-on-uncovered` | 11 violations (pre-existing Government layer; Marketplace layer clean after `deptrac.yaml` BC-13 deps) |

**DB:** `edufy_test`

## Schema delivered

- Six tables: `mkt_author_profiles`, `mkt_listings`, `mkt_submissions`, `mkt_purchases`, `mkt_live_sessions`, `mkt_author_ledger`
- F-24: `unique(payment_id) WHERE payment_id IS NOT NULL`; active purchase `(listing_id, student_id) WHERE status IN ('pending','paid')`
- Partial uniques: non-terminal `mkt_submissions`; `sale_income` (+ canon `refund_reversal` / `payout` keys on ledger)
- FK `mkt_purchases.payment_id → bil_payments` (`RESTRICT`)
- CHECK domains for statuses; `currency = 'RUB'` on money carriers; `mkt_live_sessions.timezone` + `starts_at timestamptz`
- `mkt_listings.course_id` **without FK** (волна `crs_` отсутствует, D184)
- Models + factories; morph map; `ai_tasks` prescreen subject `mkt_submissions` (Moderation agent + `ResolveSubjectScope`)
- `Identity\Domain\Enums\ConsentType::marketplace_live_participation`

## Pending work (explicit)

| Delta | Status |
|:--|:--|
| `crs_courses.scope = author_marketplace` | **Deferred** — таблица `crs_courses` отсутствует; адресат волны `crs_` / P0.15 |
| `mod_reports → mkt_listings` | Already seeded in Moderation migration; enum migration upserts if missing |

## F-31 verdict (Completion Notes)

**Подтверждена** по §0 канона: абсолютные моменты — `timestamptz` (`mkt_live_sessions.starts_at`); локальная зона live — явная колонка `timezone` (инв. 97, нет `school_id`).

## Next

**Next:** `task:plan-run 2026.08.06-EDUFY-BUILD P13.7` (Grok 4.6, D251)
