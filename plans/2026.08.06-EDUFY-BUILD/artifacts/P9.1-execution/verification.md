# P9.1 execution verification

**Item:** P9.1 — billing schema W8  
**Date:** 2026-09-18  
**Result:** GREEN

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingSchema"` | 14 passed |
| `make test ARGS="--testsuite=Arch --filter=Inv07TenancyAllowlist"` | 2 passed |
| `make test ARGS="--testsuite=Feature --filter=SettingsSeed"` | 2 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | 7 carrier migrations `bil_*` | accounts, entries, invoices, payments, entitlements, balance_checkpoints, payment_webhooks |
| 2 | Deferred FK migration | `ai_tasks.credit_account_id` + new `credit_entry_id` → RESTRICT |
| 3 | 6 PHP enums + CHECK domains | CreditEntryType, InvoiceStatus, PaymentStatus, PaymentProvider, WebhookStatus, EntitlementFeature |
| 4 | 7 models + factories | holder-morph tenancy exception on all roots |
| 5 | Inv07 allowlist | 7 explicit billing rows (D52) |
| 6 | Settings | `billing.reservation_ttl_minutes` added (D108); catalog now 10 `billing.*` keys |
| 7 | Invoice numbering | `bil_invoice_number_seq` + trigger `bil_generate_invoice_number()` |

## Schema proofs (BillingSchemaTest)

- Partial unique: `bil_payments (provider, external_id) WHERE external_id IS NOT NULL`
- Partial unique: consume reference + plan_grant period_key
- CHECK: entry_type domain, delta <> 0, currency = RUB, provider/status domains
- Webhook inbox idempotency: `unique(provider, external_event_id)`
- Entitlement idempotency: `unique(account_id, feature_code)`
- Migration rollback/reapply on Billing path

## Known deviations (Completion Notes)

| Topic | Spec | As-built | Reason |
|:--|:--|:--|:--|
| Checkpoint table | Canon `bil_credit_checkpoints` | `bil_balance_checkpoints` (D107) | Accepted decision: reconciliation snapshot carrier |
| Webhook table name | Canon `bil_webhook_inbox` | `bil_payment_webhooks` (D110) | Accepted decision |
| `seq` on entries | P9.1 mentions P0.3 verdict | No `seq` column | P0.3 removed identity seq; order via `prev_entry_id` + `id` |
| Settings count | P9.1 cites 9 `billing.*` | 10 keys in catalog | Pre-existing `billing.ledger_write_max_retries` (P0.5) already in config |
| `credit_entry_id` on `ai_tasks` | Canon F-72 removed column | Column restored with FK (D96/P9.1) | Plan item explicitly overrides F-72 for backfill path P9.2 |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.2
