# P4.2 — transfer provider/consumer contract

Date: 2026-09-24. Contract version: `transfer-notifications/v1`.

## Contract examples

These examples define the consumer expectations before the P4.2 executable
proof. `TransferNotifier` receives identifiers and scalar payload data only;
the current school context must equal `school_id`. The provider filters
recipient IDs through Identity and stores Notifications-owned rows in the
same transaction as the caller.

| Example | Input and context | Result | Notification rows | Delivery-intent rows | Foreign effect |
|:--|:--|:--|:--|:--|:--|
| valid recipient in B | existing Identity user, `school_id=B`, tenant B | accepted through the production binding | one enrollment notification in B | zero; transfer port defers channel callbacks rather than creating durable digest/parent intents | C remains byte-for-byte unchanged |
| foreign school scope | existing user, `school_id=B`, tenant A | `LogicException` from `TenantContext::assertSchool` | zero in A and B | zero | none |
| empty/unavailable recipient | empty list or unknown UUID, tenant B | accepted as an empty effective audience | zero | zero | none |
| caller transaction rolls back | valid user in B, then caller throws | exception propagates and caller rollback owns atomicity | zero after rollback | zero | none |
| same completed event twice | schema-v1 envelope, real `notify.route_event` subscriber and inbox, tenant B | first inbox process returns true; replay returns false | one event-addressed enrollment notification in B | zero | pre-existing C notification remains unchanged |

The last row defines replay at the supported consumer boundary:
`InboxDeduplicator` plus the registered subscriber. Calling the listener
directly twice is outside the delivery contract because it bypasses the inbox.

## Binding and route

- Provider port: `Contingent\Contracts\TransferNotifier::notifyRecipients`.
- Production adapter: `Notifications\Infrastructure\TransferNotifier`.
- Concrete bus: `Notifications\Application\Notify`, resolved lazily by the
  adapter so scoped dependencies are current when a transfer edge runs.
- Recipient authority: `Identity\Contracts\AccountReader`; missing account IDs
  are removed without creating a notification.
- Event: `contingent.transfer.completed`, schema version 1.
- Subscriber: `notify.route_event` resolves to
  `Notifications\Infrastructure\Listeners\RouteDomainEventListener`.
- Route: enrollment category, student audience. The event school is the active
  delivery scope; actor identity remains in the event envelope and is not
  promoted to recipient authority.

## Compatibility and ownership

P4.2 keeps the P4.1 reverse-port exception exact. Contingent does not import
Notifications internals, and Notifications does not read Contingent tables.
The public method signature and schema-v1 event payload remain unchanged.
The consumer map explicitly associates the executable contract test with the
Contingent consumer run so a provider change selects it.

## Validation evidence

All mutating commands used the P2.1-owned database
`edufy_p4_contract_a_test` and storage root
`storage/framework/testing/runs/p4_contract_a`.

| Carrier | Result |
|:--|:--|
| `make test-env-create TEST_RUN_ID=p4_contract_a` and guarded preflight | exit 0; exact isolated database/storage reported |
| `TransferConsumerContractTest.php` | exit 0; 5 tests, 32 assertions |
| `make test-module MODULE=Notifications` | exit 0; 47 discovered and executed test IDs, 241 assertions; the contract file appears once |
| `make test-module MODULE=Contingent INCLUDE_CONSUMERS=1` | exit 0; 836 discovered and executed test IDs, 3,258 assertions; the contract file and P3.2 `TransferBoundaryTest` appear once |
| P3.2 boundary proof inside the consumer carrier | commit visibility, rollback, actual `notify.route_event` delivery and duplicate job all GREEN; two worker exits 0, inbox 1, notification 1 |
| PHP syntax, scoped Pint and `git diff --check` | exit 0 |
| `make test-env-destroy TEST_RUN_ID=p4_contract_a` | exit 0; owned storage removed and resources destroyed |

The five executable contract IDs cover the production binding and valid
recipient filter, foreign-school rejection, empty/unavailable recipients,
caller rollback, and schema-v1 subscriber replay with school C preserved.

The first Notifications module run exposed an older test-topology defect:
`digest-worker.php` required the fixed database `edufy_test`. The bounded
repair replaced that local check with the P2.1 `TestResourceGuard::assertSafe`
contract. The exact Notifications module carrier was replayed GREEN; no
notification product behavior changed.

## Deferred failure modes

Worker termination during handler execution, stale claim recovery,
dead-letter exhaustion, channel acknowledgement ambiguity and operator replay
remain P6 scope. P3.2 already proves commit visibility, real queue delivery and
duplicate-job suppression; P4.2 proves the provider/consumer meaning selected
for a contract change.
