# P9.3 execution verification

**Item:** P9.3 — CreditGate, reservation TTL, escalation, credit release gate  
**Date:** 2026-09-18  
**Mechanism:** `available = balance + billing.overdraft_buffer_credits − Σ estimate(slots where started_at > now − TTL)`; `SELECT … FOR UPDATE` on paying account inside `StartAgentRun` transaction; slot row persists after TTL (D108); `billing:reservations:escalate` publishes `billing.reservation.expired` once per slot (`reservation_escalated_at`).

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=BillingGate"` | 9 passed |
| `make test ARGS="tests/Feature/AiCore/Invariants/Inv46_48_CreditGateContractTest.php"` | 4 passed |
| `make test ARGS="--filter=AgentRunnerLifecycle"` | 4 passed |
| `make test ARGS="--filter=EventRoutingRegistry"` | 4 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Billing.Contracts.{CreditGate,CreditGateSubject,GateDecision,CreditAccountResolver}` | `reserve` / `release`; typed denial reasons |
| 2 | `Application/Gate/{ReserveCredits,ReleaseReservation,ComputeAvailableCredits,EscalateExpiredReservations}` | FOR UPDATE + aggregate; TTL expiry is compute-only |
| 3 | `Infrastructure/Gate/{CreditGateService,SlotReservationRepository,CreditAccountResolverImpl,OverdueInvoiceChecker,GateMetrics}` | Slots-only aggregate; daily denial/expired metrics |
| 4 | `ai_task_slots` migration + `AiTaskSlot` model | D94 carrier; `initiated_by` for escalation routing |
| 5 | `AiTaskRunWriter` slot insert + terminal `ReleaseReservation` | Wired from `StartAgentRun` |
| 6 | `billing:reservations:escalate` + `billing.reservation.expired` event | P5.3 route `audience=billing`; outbox + notify |
| 7 | `UnpricedCreditGate` binding removed from `AiCoreServiceProvider` | Priced gate required from Billing boot check |
| 8 | `tests/Feature/Billing/Gate/**` | Canon A.7, concurrency, TTL, EXPLAIN, escalation idempotency |

## Release gates

| Gate | Status |
|:--|:--|
| Credit pricing (`CreditGate`) | **Removed** — real priced implementation bound |
| LLM driver (OQ-18) | **Remains** — prod AI rollout still blocked without configured `LlmPort` |

## Known deviations

| Topic | Note |
|:--|:--|
| Escalation recipients | Routing delivers to `initiated_by` only; school-admin fan-out deferred until a tenancy-safe `Identity`/`Contingent` reader exists (raw `idt_school_staff` breaks INV-07). |
| P8.1 partial unique on `ai_tasks` | Reversed for P9.3: dedicated `ai_task_slots` table is the reservation carrier. |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P9.4
