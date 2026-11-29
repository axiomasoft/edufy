# Paid execution and recovery

A school requests a priced AI task. AiCore records what the caller requested, Commerce holds enough credits for the work, and a worker invokes the provider. Each step commits independently. To decide whether to retry after an interruption, first identify which owner has already recorded an outcome.

## Admit the charge

AiCore binds the quoted amount, agent, school, request identity and logical account reference to its run intent. The school holder has the form `school:<uuid>`. Commerce resolves that reference to a credit account under a row lock. An ambiguous account stops admission. Amounts use integer minor units, with 10,000 minor units per XCR credit.

For a new reserve, Commerce checks the holder's overdue-invoice policy and subtracts the sum of its `reserved` and `expired` reservations from the account balance. A successful reserve holds the amount. Capturing the reservation creates the ledger debit. Thus ten credits with an unsettled eight-credit reservation leave two credits available, even if that reservation's lease has expired.

The caller and operation ID identify the reservation. An exact replay returns the original reservation, including after expiry or a policy change. A changed request hash conflicts. Missing-account, overdue-invoice and insufficient-credit refusals increment the daily admission counter. The counter is observational. Use the command outcome, reservation and ledger entry to determine financial state. [ReserveCredits](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Billing/src/Application/Reservations/ReserveCredits.php) · [Wire durability cases](https://github.com/axiomasoft/edufy/blob/main/modules/commerce/Billing/tests/Feature/Reservations/WireDurabilityTest.php)

## Recover at the point of interruption

| Observation | Owner behavior | Evidence required to continue |
| --- | --- | --- |
| The reserve request timed out | AiCore retains the operation and reconciles with Commerce. | The existing reservation and its exact request binding. |
| The lease expired before provider dispatch | The worker refuses dispatch. A known, undispatched execution can release its hold. | The recorded dispatch state and Commerce's settlement result. |
| A provider may have executed, but its response is missing | AiCore retains the hold and marks the outcome for recovery. Dispatching again could repeat the work. | A definitive provider outcome. An uncertain outcome blocks release and publication. |
| The provider completed, but capture acknowledgment was lost | AiCore queries the reservation outcome and preserves the original settlement operation for a retry. | Commerce's confirmed capture for this task and amount. |
| Commerce captured, but local publication failed | Local finalization can resume with the saved result. Recovery has a bounded retry budget. | The confirmed settlement and matching task, execution and intent. |
| The task, quote, reservation or school has changed | AiCore blocks disclosure or marks the conflicting obligation for operator handling. | The original matching identities. A successful debit by itself cannot authorize arbitrary output. |

The confirmation guard checks the school, task, agent, reservation, logical account and amount. When the task carries an operation ID or request hash, those values must match too. An unpaid homework proposal remains unavailable for attestation. The subsequent teacher decision and official mark have their own [approval rules](./run-lifecycle#confirm-a-proposal). [RunIntentBinding](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Run/RunIntentBinding.php) · [RunPaymentGuard](https://github.com/axiomasoft/edufy/blob/main/modules/ai/AiCore/src/Application/Run/RunPaymentGuard.php)

## Check the owner boundary

`RunLeaseRuntimeTest` covers interrupted provider and settlement workers, stale heartbeat replies, mismatched bindings, limits on renewal and recovery after a lost commit acknowledgment. `PaidSettlementInvariantTest` checks that one capture produces one ledger consumption, release leaves no debit and expired holds remain funded. `CommerceReservationContourTest` exercises the AiCore client against the real Commerce HTTP application. The provider used by a feature test is a separate dependency. Check [AI integration boundaries](./integration-boundaries) when evaluating a deployment.

```sh
tools/bin/suite ai AiCore integration --filter=RunLeaseRuntimeTest
tools/bin/suite commerce Billing integration --filter=PaidSettlementInvariantTest
```
