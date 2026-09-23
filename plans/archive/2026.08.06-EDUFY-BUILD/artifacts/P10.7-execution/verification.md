# P10.7 verification

**Date:** 2026-09-18  
**Item:** P10.7 — Read-models W9 (parent digest + school analytics daily)

## Tests

```text
php artisan test --filter=Analytics
→ 11 passed (17 assertions)
```

Coverage by spec checkpoint:

| # | Check | Result |
|:-:|---|:---:|
| 1 | Disputed mark hidden by ParentVisibility → not in digest `last_mark_at` | PASS |
| 2 | No forbidden table refs outside `Application/Sources/` | PASS (grep 0) |
| 3 | Duplicate digest event → 0 row changes | PASS |
| 4 | Nightly job twice same date → identical row | PASS |
| 5 | Nightly run does not rewrite day-before-yesterday | PASS (hash) |
| 6 | `backfill --from --to --confirm` logs rewritten dates only | PASS |
| 7 | `ai_credits_burn_rate_pct` via `CreditLedgerQuery` mock | PASS |
| 8 | Functional unique `(parent, student, school)` × 3 contexts | PASS |
| 9 | Performance log with duration_ms + row_count | PASS |

## Architecture

- Owner read contracts: Journal, Moderation, Showcase, AiCore, Contingent
- Analytics adapters: `Application/Sources/*` only cross-module boundary
- Outbox handler: `analytics.digest_project` → `DigestSubscriber`
- Incremental window: D-1 nightly; explicit backfill command
- deptrac + MODULE_MAP edges: Analytics → AiCore, Moderation, Showcase, Billing

## Carry-forward

```text
bash scripts/check-carry-forward.sh → GREEN
```
