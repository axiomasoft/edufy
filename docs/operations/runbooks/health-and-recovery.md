# Health and recovery

Use the affected release's environment and bundle. Identify the role first. HTTP, worker and scheduler containers can fail independently.

For readiness responses, structured logs and process heartbeat failure reasons, see [Diagnose service health](./runtime-signals.md).

## Check a role

```bash
make prod-ps
make prod-doctor SERVICE=school-http
make prod-logs SERVICE=school-worker
make prod-artisan SERVICE=school ARGS="about"
```

The doctor checks that a service has a running long-lived container and passes its configured health check. It also requests `/up` inside each HTTP container. Workers and schedulers have heartbeat checks. Individual scheduled commands and durable delivery outcomes require separate inspection.

Use `/ready` to check whether a service can use its own resources. Services with a schema check database connectivity and the transport signals below. Failures produce HTTP 503 with the failed check. Schema-free services report process readiness. The endpoint makes no calls to neighboring services.

## Transport readiness

Producer checks `outbox_age` and `outbox_dead` come from the local `carrier_outbox`. Check the relay worker when unsent events age or reach the dead state.

Consumer checks come from `integration.consumer_diagnostics_v1()` and cover deliveries assigned to the service's database login. They also apply to services without a local outbox.

| Check | Configuration | Default | Operator response |
| --- | --- | --- | --- |
| `consumer_lag` | `runtime.readiness.consumer_max_age_seconds` | 300 seconds | Check consumer worker health and throughput. The age starts at the oldest eligible delivery's `available_at`. |
| `consumer_dead` | `runtime.readiness.consumer_dead_max` | 0 | Investigate the handler or dependency failure behind exhausted retries. Correct the cause before replaying. |
| `consumer_quarantined` | `runtime.readiness.consumer_quarantined_max` | Unset | Check the deployed consumer's event-version support and the quarantine reason. Replay after the consumer can handle the event. The count is informational until a numeric limit is set. |
| `consumer_gap` | — | Informational | Check for a missing predecessor or stalled replay if the count persists. This check always reports `ok` so a temporary ordering gap keeps the service available while waiting for the predecessor. |

A value above its configured limit produces HTTP 503. A failed `consumer_deliveries` check means the diagnostic query itself failed. Check database access, the deployed function and the runtime role grants in the affected release. During a rollout, an absent function or schema leaves the producer checks available.

## Crisis inbox backlog

Notifications schedules `notifications:deliver-crisis-inbox` and `notifications:deliver-manual-crisis-inbox` every minute. Both retry pending and uncertain carrier intents after upstream reads become available. Monitor the command exit status and the age of unresolved rows. The warnings `notifications.crisis.inbox_unresolved` and `notifications.manual_crisis.inbox_unresolved` identify the affected delivery.

Check the failing event and upstream contact or stakeholder lookup. Restore missing recipient data or owner availability. Drain bounded batches through the normal owner commands after correcting the cause.

```bash
make prod-artisan SERVICE=notifications ARGS="notifications:deliver-crisis-inbox --limit=100"
make prod-artisan SERVICE=notifications ARGS="notifications:deliver-manual-crisis-inbox --limit=100"
```

The workers select batches of 1–100 rows, with a default of 20. Manual crisis delivery selects the oldest first. AI crisis delivery sorts by state, then age. A persistent failure among the first rows can keep later work waiting. Compare the oldest unresolved event across successive runs. A command reports failure while its selected batch has unresolved deliveries.

## Ambiguous external notification

The external relay can exit successfully while delivery needs operator action. Inspect `notification_external_intents` for aged `submitting`, `uncertain` and `operator_needed` rows. Use the delivery key, provider key and recipient results to obtain the status of the original submission at the provider. Confirm the actual result before any resubmission. A second external send can duplicate a message already accepted by the provider.

The minute schedule calls `notifications:relay-external-intents`. The relay picks `pending` or `submitting` rows and takes a per-intent advisory lock. A worker recovering a `submitting` row asks the provider for status using the saved recipient key. The following outcomes apply separately to each recipient.

| Provider status on recovery | Recorded state | Operator interpretation |
| --- | --- | --- |
| Accepted | `confirmed` | The provider accepted the original delivery. |
| Rejected | `failed` | Inspect the recorded rejection. |
| Absent | `pending` | The worker may attempt this delivery again. |
| Indeterminate | `operator_needed` | Confirm the original result with the provider before taking further action. |

A delivery that receives an ambiguous result during the initial submit enters `uncertain`. A legacy single-recipient row with a provider key can be reconciled. Missing recipient state for a batch leaves the reason `missing_recipient_state`. The relay's success exit reports that the pass completed. Monitor row ages and terminal state counts separately. The state transitions are implemented in `modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php`.

## Consent revocation

The AI scheduler runs `ai:consents:apply` every minute. Check its exit status and unresolved count when revocations remain in `submitting`, `uncertain` or `failed`. Restore Identity access and check the active AI session state before reconciling. The operator command accepts explicit submitting or uncertain IDs, a reason and an optional operator identifier.

```bash
php apps/ai/artisan ai:consents:reconcile \
  --id="$INTENT_UUID" --reason="$RECONCILIATION_REASON" --operator="$OPERATOR_ID"
```

Run it in the target AI application environment. Inspect its reconciled, failed and unresolved counts. Successful reconciliation confirms the carrier intent and records an audit entry. Supply 1–20 intent UUIDs and a reason of at most 500 characters. The command deduplicates the UUIDs. It validates the entire selection before applying it. Both reconciliation and scheduled application share one session-level advisory lock across the owner check. If another worker holds the lock, wait for its outcome before retrying.

For a failed-state row, inspect Identity's current consent and the affected AI session's media mode. That state is outside the explicit-ID reconciliation command. The scheduled command's nonzero exit and the warning `ai.biometric_consent.unresolved` warrant investigation even when the scheduler heartbeat is healthy.

## AI partitions

The release prepares partitions for the current week and four weeks ahead. Run the maintenance job regularly under `ai_maintenance` with its own credentials. Monitor the job exit status. The ordinary AI scheduler runs with runtime privileges.

```bash
"${PROD_PHP:-php8.6}" tools/bin/db maintenance ai ai:ensure-partitions
```
