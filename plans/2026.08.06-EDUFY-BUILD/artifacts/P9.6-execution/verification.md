# P9.6 execution verification

**Item:** P9.6 — Reconciliation tail (A/B), spend report, bill-shock guardrails  
**Date:** 2026-09-18  
**Mechanism:** Equation A (`billing:reconcile:chain`) validates ledger chain from checkpoint tail only — breaks create SEV incidents via audit + `billing.chain.break` (no ledger repair, inv. 53). Equation B (`ai:reconcile:credits`) in AiCore scans per-school completed tasks and orphan consumes; repairs via `CreditLedger::consume` or compensating `adjustment` with comment. Burn-rate (75/90/100) and low-balance alerts fire post-`consume` with cache idempotency; all billing alerts route through P5.3 registry. Spend report aggregates `ai_tasks` × ledger consume by `agent_code`/`student_id`/`initiated_by`.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="tests/Feature/Billing/Reconciliation tests/Feature/AiCore/Reconciliation"` | 11 passed |
| `make test ARGS="tests/Arch/BillingAiCoreBoundaryTest.php"` | 1 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Application/Reconciliation/{ReconcileChain,ChainBreakIncident}.php` | Tail-only by `last_seq`; `--full` for explicit replay |
| 2 | `Application/Alerts/{BurnRateAlerts,LowBalanceAlerts}.php` | Wired from `AppendEntry` after consume / balance check |
| 3 | `Infrastructure/Metrics/BillingMetrics.php` | Chain breaks, tail rows, checkpoint age, bijection repairs |
| 4 | `AiCore/Application/Reconciliation/{ReconcileCreditBijection,CreditSpendReport}.php` | D112: AiCore owns `ai_tasks`; reads ledger via contracts/allowlisted tables only |
| 5 | Console commands + scheduled jobs | `billing:reconcile:chain` (02:30), `ai:reconcile:credits` (03:00), `ai:credits:spend-report` |
| 6 | Event registry + routing | `billing.balance.low`, `billing.chain.break`, `billing.burn.threshold`, `aicore.credit.bijection_repair` → `notify.route_event` |
| 7 | `tests/Feature/Billing/Reconciliation/**` + `tests/Feature/AiCore/Reconciliation/**` | 11 tests / 36 assertions |
| 8 | `tests/Arch/BillingAiCoreBoundaryTest.php` | Billing must not import AiCore models |

## Test coverage (plan cases a–g)

| Case | Covered by |
|:--|:--|
| (a) artificial chain break detected, incident, ledger unchanged | `ChainReconciliationTest` |
| (b) completed task without entry backfilled once | `CreditBijectionTest` |
| (c) orphan consume → adjustment with comment | `CreditBijectionTest` |
| (d) tail row count published (not full history) | `ChainReconciliationTest` |
| (e) burn 75/90/100 once each | `BurnRateAlertsTest` |
| (f) Billing does not import AiCore models | `BillingAiCoreBoundaryTest` (+ `ResolveEntitlement` uses `DB::table`) |
| (g) spend report Σ matches consume | `CreditSpendReportTest` |

## Known deviations

| Topic | Note |
|:--|:--|
| Equation C / T-5 | **Not implemented** — `feature_usages` removed with D109/H-2; two-account reconciliation only |
| Tail boundary | Uses `last_seq` offset (not `created_at`) — aligns with checkpoint writer semantics |
| Guardrails 3–5 | Verified present: P9.3 hard-stop gate, P9.4 structural anti-overage, P9.5 auto-topup guard (not post-consume wired) |
| Auto-topup post-consume | `RunAutoTopup` service exists; async trigger after consume deferred (P9.5 scope) |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.7
