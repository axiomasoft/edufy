# P9.5 execution verification

**Item:** P9.5 — External money boundary (invoices/payments FSM, webhook inbox, auto-topup, overdue sweep)  
**Date:** 2026-09-18  
**Mechanism:** `InvoiceMachine` / `PaymentMachine` on `StateMachinePort` with ledger side-effects in transition writers (`purchase`/`refund`/`adjustment` via `CreditLedger` in same FSM transaction); idempotent webhook inbox `bil_payment_webhooks` via `insertOrIgnore` on `(provider, external_event_id)`; `PaymentProviderPort` with null/manual/fake drivers; auto-topup guard + `billing.auto_topup_allowed`; overdue sweep command.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingPayments"` | 10 passed |
| `make test ARGS="--testsuite=Feature --filter=BillingWebhooks"` | 3 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Domain/StateMachines/{InvoiceMachine,PaymentMachine}.php` | DP-07 §2.3 edges verbatim |
| 2 | `Application/Invoices/{IssueInvoice,CancelInvoice,MarkInvoicePaid,SweepOverdueInvoices,InvoiceTransitionWriter,ResolvePostpaidInvoicing}.php` | Postpaid timing via FSM payload; compensating adjustment on cancel |
| 3 | `Application/Payments/{RegisterPayment,ConfirmPayment,RefundPayment,PaymentTransitionWriter}.php` | Refund ledger in `payment.refund` transition |
| 4 | `Application/Webhooks/{ReceiveProviderWebhook,ProcessWebhookEvent}.php` | Inbox dedup; async processing |
| 5 | `Application/Topup/{RunAutoTopup,AutoTopupGuard}.php` | In-flight guard via pending auto-topup payment |
| 6 | `Contracts/PaymentProviderPort.php` + `Infrastructure/Payments/*` | Null rejects webhooks; manual/bank_transfer E2E; fake for tests |
| 7 | `Presentation/Http/PaymentWebhookController.php` + console commands + `routes.php` | `POST /billing/webhooks/{provider}`; sweep + process jobs |
| 8 | `config/billing.php` + `BillingServiceProvider` bindings | FSM registration, scheduled commands |
| 9 | `tests/Feature/Billing/Payments/**` + `tests/Feature/Billing/Webhooks/**` | Groups `BillingPayments` (10) / `BillingWebhooks` (3) |

## Test coverage (plan cases a–h)

| Case | Covered by |
|:--|:--|
| (a) duplicate webhook → one inbox row, one purchase, both 200 | `WebhooksTest` inbox |
| (b) refund ledger failure rolls back payment transition | `PaymentsTest` refund atomicity |
| (c) postpaid vs prepaid purchase timing | `PaymentsTest` invoice FSM |
| (d) postpaid cancel → adjustment not deletion | `PaymentsTest` compensating adjustment |
| (e) null driver rejects webhook; manual E2E | `WebhooksTest` reject + `PaymentsTest` manual path |
| (f) auto-topup disabled + parallel guard | `PaymentsTest` auto-topup |
| (g) overdue sweep + block_new_ai gate | `PaymentsTest` overdue |
| (h) 50 parallel invoice issues → unique numbers | `PaymentsTest` invoice numbers |

## Known deviations

| Topic | Note |
|:--|:--|
| Webhook dedup implementation | Uses `insertOrIgnore` instead of catch `UniqueConstraintViolationException` — PostgreSQL aborts outer test/request transaction on constraint failure under `RefreshDatabase`; semantics unchanged (200 on duplicate) |
| School billing settings in tests | `SettingsPort` mock (Grants pattern) — direct school-scope writes blocked by inactive `SetScopeLevel` |
| `CreditLedgerService::refund()` | Delta sign aligned with DP-07 (−delta for money refund) |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.6
