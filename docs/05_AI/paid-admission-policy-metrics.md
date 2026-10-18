# Paid admission policy and metrics

Current domain criteria, source pins and unresolved obligations are recorded below. Component evidence retains its original limits. Execution labels and dated receipts in the historical correspondence describe provenance; they are not inputs to current validation or evidence of whole-program acceptance.

This bounded child supplements [the paid settlement assertion mapping](paid-settlement-invariant-assertion-map.md).
It proves the two available CreditGate predicates (O5 metric and O13 overdue refusal).
O8 once-only expiry notification delivery remains **OPEN**. CreditGateTest stays
`pending:C4.2`; the latest ledger inventory remains 11 pending paths. C4.2/C/D,
financial-holder authority F03/Q10, and R03F2/Q14 are not closed by this evidence.

## Preserved original assertions

`modules/commerce/Billing/tests/Feature/Gate/CreditGateTest.php` is unchanged,
SHA-256 `1df9a3f43ee05ae51b816cd9e0e81431421992d5890cd1de117b97eb962e832c`.

| Original block | Native proof and remaining bound |
|---|---|
| L46 `reproduces canon A.7: 75 balance and price 1.0 allow 75 of 120 reserves` (O5) | `PaidSettlementInvariantTest` retains 75 funded holds and 45 insufficient-credit refusals, and now asserts an exact daily-denial increase of 45, satisfying the original `>=45` metric. No debit occurs. |
| L301 `blocks new runs when overdue policy is block_new_ai` (O13) | `WireDurabilityTest` uses committed Billing account/invoice records, actual `commerce_runtime` LOGIN and the real settings snapshot/override adapter. An issued overdue-date invoice permits admission; the named `invoice.overdue` edge makes its matching holder refuse with `commerce.overdue_invoice`. Another holder ID or type does not block the account. |
| L161 `escalates expired reservations only once through billing:reservations:escalate` (O8) | **OPEN**: the existing event and route are present, but neither a valid native pre-task event nor actual once-only delivery is available. Details below. |

Within the predecessor's 26-block mapping, inherited unchanged proof plus this
child accounts for 25 native blocks and one OPEN block. This is assertion
disposition accounting, not 25 new tests or whole-parent acceptance.

## Behavior and metric semantics

`Application/Gate/CheckOverdueInvoices` holds the adopted policy predicate, using
only Billing models and `SettingsPort`. The legacy infrastructure checker delegates
to it without changing its constructor or capability guard. Native reserve calls
the same predicate through the owning Application layer; no foreign AI scan,
Application-to-Infrastructure dependency or cross-owner financial transaction is added.

Existing caller/operation and exact request-hash checks precede current policy.
Reserve rechecks the operation after acquiring the account lock so a concurrent
retry also replays when the original hold exhausted the account. Policy refusal
does not create a reservation, alter balance, append a ledger entry, or free any
reserved/expired custody. Previously accepted settlement and rollback predicates remain.

`AdmissionMetrics` connects reserve to the existing `GateMetrics` cache counter.
Its key remains `billing.gate.denials.Y-m-d` in the configured cache store, shared
across accounts/callers within that cache namespace. It observes each executed
missing-account, insufficient-credit or overdue admission refusal. It does not
count successful replays, changed-body conflicts or unavailable-policy errors.
Retained wire refusals replay without executing admission and therefore do not
increment it again; a direct rejected Application invocation has no durable refusal
receipt and another invocation is another observation. The counter is separate
from SQL rollback and durable command custody. Tests use the runner's isolated
array cache: they prove this existing observation behavior, **not distributed,
crash-durable or exactly-once telemetry**.

## Expiry delivery blocker and resumption

The frozen `contracts/commerce/events/billing.reservation.expired/v1.schema.json`
requires `payload.task_id` and `payload.agent_code` (L23–42), permits only the
existing account/initiator fields, and demonstrates school-scoped routing.
`Application/Gate/EscalateExpiredReservations` is the actual legacy producer: it
reads `SlotReservationRepository`, obtains the school from the account holder,
publishes task/agent/account/initiator facts, and marks the legacy slot escalated.
Its execution capability is currently unavailable. That producer has not been
reintroduced into native reserve.

Native `bil_reservations` stores caller/operation/hash/account/amount/purpose/lease
and custody state; it has no authoritative task, initiator or event school. AI
reserves before creating/linking the task. A purpose string or operation UUID
cannot supply those missing facts. The adopted Notifications route is
`billing.reservation.expired -> billing` in `resources/event-routing.php`.
`ResolveRecipients::billingRecipientIds` requires `initiated_by`; the general
`RouteDomainEventListener` is guarded by unavailable `notifications.events.route`.
Enqueue or unknown status cannot prove delivery.

Resume O8 only with an adopted native source of all required event/scope/recipient
facts and an available actual delivery/receipt path that proves the original
once-only predicate. This child neither changes the frozen event/schema nor
invents a task, principal, school, notification policy or delivery acknowledgment.
Expired busy holds remain funded until explicit known settlement.

## Executed evidence

Evidence root: `storage/hybrid/c42-native-paid-admission-policy-metrics/`.
`commands.jsonl` preserves exact commands, exits, timestamps, log hashes and dirty
source hashes; `inputs.json`, `inspection.json`, and `verification.json` preserve
the source/history, blockers, native report hashes and source/vendor correspondence.

- `php tools/bin/test commerce 'PaidSettlementInvariantTest|ReserveConcurrencyTest|WireDurabilityTest|ReserveWireTest'`: exit 0, run `l6742c410f1`, 37 cases / 304 assertions, zero failures/errors/skips. Per-file counts: 11 + 5 + 12 + 9. Includes five-process capacity/caller-operation races, expired custody, capture/release, rollback and durable command recovery.
- `php tools/bin/test commerce WireDurabilityTest`: final exit 0, run `l1942bb2386`, 12 cases / 126 assertions, including five added runtime cases. Repeated only after strengthening hash/legacy assertions and preserving the legacy constructor. Earlier attempts remain in the command receipts and are not added to counts.
- `php tools/bin/test commerce ReservationRollbackTest`: exit 0, run `lae7ff4cee1`, four cases / 12 assertions. Its local setup now seeds the existing BillingPolicy snapshot required by admission; the reserved/expired/captured/released downgrade-custody assertions are unchanged. No shared helper or grouping was changed.
- Nonoverlapping final proof: 41 cases (25 unchanged cases from the first run plus the final 12 and rollback four); the recorded assertion totals above are not additive. Marketplace's empty companion run is `no-tests`, exit 3, **NOT RUN**. Legacy CreditGateTest is deferred, not passed.
- Pint, Deptrac, static architecture rules, Commerce isolation level 0/CDA, contracts/compatibility, workspace/manifest, ledger and diff checks are recorded in the same receipts. No schema, SQL object, dependency, shared fixture or owner grouping change calls for a broader owner/full gate here. Group acceptance remains the coordinator's work.
