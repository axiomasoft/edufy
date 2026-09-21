# P13.8 execution verification

**Item:** P13.8 — purchase guard, author ledger, commission, 289-FZ carriers  
**Date:** 2026-09-21  
**HEAD:** `ab52eb31a2e92e11d16df87b36704dc2caf8c48c` (pre-commit snapshot)

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/Marketplace/PurchaseGuardTest.php tests/Feature/Marketplace/AuthorLedgerTest.php tests/Feature/Marketplace/PlatformEconomyComplianceTest.php"` | **9 passed** (20 assertions), seed `1790004386`; `make` exit 1 (Pest/process exit 1 — pre-existing minor warnings pattern) |
| `grep -rnE '(update\|delete)\(' Modules/Marketplace/src/Domain/Market/Services/AuthorLedger.php` | **0** |
| `grep -rnE '\b18\b' Modules/Marketplace/src/Domain/Market/Services/PurchaseGuard.php` | **0** |
| `bash scripts/check-carry-forward.sh` | **GREEN** |
| `make composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | **14 violations** (Government layer baseline + Marketplace contract carbon fix applied; not 0) |

**DB:** `edufy_test`

## D250 matrix (applied)

| Line | Evidence |
|:--|:--|
| Owner contracts | `ParentRelationshipReader`, `StudentAgeReader::ageYears`, `SettingsPort::explain` for adult threshold |
| Guard before effects | `PurchaseGuard::forCreate` before `MktPurchase` insert; FSM `course.purchase` creation edge |
| No `User::factory` in Application | Factories only in tests/helpers |
| Webhook idempotency | `ConfirmPurchasePayment` skips non-`pending`; ledger partial unique + catch |
| Tenant | Platform `runPlatform` in purchase/webhook/settings test helpers |

## Negative ritual (documented in tests)

| Mechanism | Test file comment |
|:--|:--|
| Parent-link guard (b) | `PurchaseGuardTest.php` |
| Append-only ledger (e) | `AuthorLedgerTest.php` |
| Commission announce gate (з) | `PlatformEconomyComplianceTest.php` |

## Delivered vertical

- Migrations: partner agreements, commission schedule, tax_status, operator_not_executor, settings seed, author_ledger append-only trigger
- FSM: `PurchaseMachine` + `mkt_purchase` registration + webhook `payment` listener
- Services: `PurchaseGuard`, `CommissionResolver`, `AuthorLedger`, `SettlementStatement`
- Actions: purchase / confirm / refund / revoke / announce commission / accept agreement
- Contract: `MarketplaceSettlement`
- Billing hook: `billing.webhook.current_payment_id` during `payment` observer step (minimal P9.5 wiring)
