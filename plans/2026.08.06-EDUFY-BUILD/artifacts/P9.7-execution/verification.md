# P9.7 execution verification

**Item:** P9.7 — Billing invariant layer (13 numbered + 2 unnumbered) + `bil_` retention/erasure  
**Date:** 2026-09-18  
**Mechanism:** Per-invariant detectors in `Modules/Billing/src/Infrastructure/Detectors/` with 3-part ritual tests (`clean→[]`, `dirty→violators`, negative rejects at DB/Policy/FSM layer). Lifecycle via `BillingLifecycleHandlers` + `#[PersonalData]` on three payer carriers. Inv 80 via `BillingPerimeterModelList` + arch scan.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingInvariants"` | 45 passed (80 assertions) |
| `make test ARGS="--testsuite=Arch --filter=BillingPerimeter"` | 3 passed |
| `tests/Arch/DataLifecycleCoverageTest.php` (with test env) | 4 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | 14 detectors under `Infrastructure/Detectors/` | Arbitrary-slice queries returning violator IDs |
| 2 | 16 test files under `tests/Feature/Billing/Invariants/` | `@group('BillingInvariants')`, negative rituals on each rule |
| 3 | `BillingLifecycleHandlers.php` | 4 carriers: entries, invoices/payments, credit_accounts with named legal basis |
| 4 | `#[PersonalData]` on `CreditAccount`, `Invoice`, `Payment` | Arch P5.4 coverage green |
| 5 | `BillingPerimeterModelList` + `tests/Arch/BillingPerimeterTest.php` | Inv 80 B2C `bil_` holders |
| 6 | `RunBillingDetectorsCommand` (`billing:detectors`) | Orchestrates all billing detectors in platform context |
| 7 | `EquationCWaiverTest` | Equation C absent as named H-2 deviation, not green no-op |

## Invariant coverage summary (15 rules: 13 numbered + 2 unnumbered)

| Rule | Mechanism (escalation where P0.11 silent) | Detector | Test |
|:--|:--|:--|:--|
| 2 | append-only trigger + row-lock balance_after | `AccountBalanceMismatchDetector` | `Inv02_AppendOnlyChainTest` |
| 6 | partial unique consume(reference) | `UnconsumedCompletedTaskDetector` | `Inv06_46_SingleConsumePerRunTest` |
| 41 | single txn completed+consume | `OrphanConsumeEntryDetector` | `Inv41_ConsumeInCompletionTransactionTest` |
| 45 | `EntitlementPort` (port only; publish path P10/P12) | contract on `ResolveEntitlement` | `Inv45_EntitlementRecheckPortTest` |
| 46 | consume reference required | `ConsumeWithoutReferenceDetector` | `Inv06_46_SingleConsumePerRunTest` |
| 47 | reset expiry min(remainder, balance) | `GrantExpiryOverburnDetector` | `Inv47_GrantBurnsFirstTest` |
| 48 | `CreditGate` slot aggregate | gate contract | `Inv48_BalanceGateTest` |
| 49 | partial unique plan_grant | `DuplicatePlanGrantDetector` | `Inv49_ResetIdempotencyTest` |
| 50 | purchase-only path (no auto-overage) | source scan + entry-type contract | `Inv50_NoAutoOverageTest` |
| 51 | postpaid purchase on issued | `IssuedPurchaseWhenPrepaidDetector` | `Inv51_PostpaidRulesTest` |
| 52 | platform role + comment | `ManualEntryViolationDetector` | `Inv52_ManualEntryAuthorityTest` |
| 53 | one-way repair (A incident, B append, C waived) | `ChainBreakDetector` | `Inv53_OneWayRepairTest` |
| 78 | ai_tasks XOR CHECK | AiCore xor + billing test | `Inv78_PayingContextTest` |
| 80 | perimeter model list | `B2cBillingHolderExposureDetector` | `BillingPerimeterTest` |
| D111 refund | payment.refund ⇒ ledger refund txn | `RefundedPaymentWithoutLedgerDetector` | `RefundEntryRuleTest` |
| D110 webhook | unique inbox | `DuplicateWebhookInboxDetector` | `WebhookIdempotencyTest` |

**Escalated (P0.11 registry silent):** all numbered billing invariants 2/6/41/45/46–53/78/80 — mechanisms taken from phase implementation + research §5, not self-assigned outside escalation rule.

## Known deviations

| Topic | Note |
|:--|:--|
| Equation C / T-5 | Waived H-2 — `EquationCWaiverDetector` + test; no third-account reconciliation |
| Inv 45 publish path | Port/contract only; full publish invariant deferred to P10/P12 |
| P0.11 enforcement registry | Covers 74–102 only; billing numbers escalated per D-class F-77 |
| `bil_credit_accounts` erasure | Retain (not anonymize holder) — financial ledger coupling per inv 2/53 |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.1
