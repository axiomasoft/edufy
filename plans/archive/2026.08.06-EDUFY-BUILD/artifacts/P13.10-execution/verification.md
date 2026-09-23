# P13.10 execution verification

**Item:** P13.10 — invariants 97–102, `mkt_` retention/erasure, B-MKT acceptance
**Date:** 2026-09-22
**Parent HEAD:** `7e040521aa4bb83e314af9eadf0415012df78623`
**Executor:** grok-4.7. Cursor launch adapter returned `ROUTE_LAUNCH_UNAVAILABLE` (process is not a Cursor agent argv launch). Required route is implementation/high; attested actual is frontier/high.
**DB:** `edufy_test`

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | DB_OK, `edufy_pgsql` healthy, database `edufy_test` |
| `make test ARGS="tests/Feature/Marketplace/Invariants tests/Feature/Marketplace/MarketplaceAcceptanceTest.php"` | **21 passed** (51 assertions), seed `1790091684`, exit 0 |
| `make test ARGS="--testsuite=Feature"` | **1522 passed** (5920 assertions), seed `1790091740`, duration 892.56s, exit 0, 0 failed, 0 risky |
| `make test ARGS="--testsuite=Unit,Arch"` | **101 passed** (1509 assertions), seed `1790092648`, exit 0; includes `DataLifecycleCoverageTest` |
| `bash scripts/check-carry-forward.sh` | GREEN, MISSING 0 |
| `vendor/bin/deptrac analyse --fail-on-uncovered` | Violations 0, Uncovered 0, Errors 0 |
| `vendor/bin/pint --dirty` | PASS, 95 files |
| `vendor/bin/phpstan analyse Modules/Marketplace/src/Domain/Lifecycle Modules/Marketplace/src/MarketplaceServiceProvider.php` | 0 errors |
| `vendor/bin/phpstan analyse Modules/Marketplace/src` | 76 errors, none in `Domain/Lifecycle` or `MarketplaceServiceProvider.php` |

## Invariant coverage

| Inv | Mechanism | Negative ritual |
|:--|:--|:--|
| 97 | migration `school_id` scan + every `mkt_*` model on the inv. 80 perimeter list | sample source that references `MktPurchase` is reported |
| 98 | `PurchaseGuard` adult age and parent↔student link (extended F-84) | stranger adult `PurchaseListing` rejected |
| 99 | single `sale_income` detector + append-only ledger | `UPDATE mkt_author_ledger` raises `QueryException` |
| 100 | published listing requires the latest approved submission; one open submission | second open row hits `mkt_submissions_active_listing_uniq` |
| 101 | consent and recording before `live` | paid minor seat without listing consent cannot start |
| 102 | withdrawal does not revoke paid access | edge-case 4: author suspension leaves listing status and paid access unchanged; operational revoke is `course.revoke_access` |

## Lifecycle (D53)

- `MktAuthorProfile`, `MktPurchase`, `MktLiveSession` carry `#[PersonalData]` and registered handlers.
- `mkt_author_ledger`, `mkt_partner_agreements`, `mkt_listings`, `mkt_submissions` register explicit **retain** verdicts.
- Student erasure purges a sole-student recording, writes the destruction act, and keeps the session row. A recording shared with another paid student stays.
- Purchase erasure moves `student_id` or `buyer_id` onto a per-subject tombstone user so the financial row and the `(listing_id, student_id)` unique index both survive. Ledger rows are not deleted.
- `privacy.mkt_author_profile_retention_days` default is **0** until P0.13 names a term.
- Platform `#[PersonalData]` is one subject per class. Buyer coverage is the purchase erasure handler, not a second attribute.

## D250 row P13.10

| Gate | Evidence |
|:--|:--|
| Marketplace + Government regression | full Feature suite, seed `1790091740` |
| Feature discovery, 0 failed/risky, exit 0 | 1522 passed, exit 0 |
| Unit/Arch | 101 passed, seed `1790092648` |
| Pint / Deptrac | dirty Pint PASS; Deptrac 0/0/0 |
| PHPStan | lifecycle paths 0 errors; module-wide 76 pre-existing errors outside this delta |

## Canon gaps (not closed here)

- Inv. 98 registry text still omits the buyer↔student link. Edit belongs to **P0.11**.
- Wave registry §6 still has no `mkt_` entry. Edit belongs to **P0.15**.
- 289-FZ scope and the pre-trial complaint workflow stay outside this branch.
- P0.13/OQ-22 named no statute and no retention term. Ledger retain is structural. The invented 402-FZ citation was not used.
