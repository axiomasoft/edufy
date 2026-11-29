# Operator Recovery & Maintenance Runbook

Operational recovery procedures for durable carrier intents, external notification delivery, biometric consent revocations, and AI partition maintenance.

---

## 1. AI & Manual Crisis Inboxes

- **Workers:**
  - AI crisis inbox: [DeliverCrisisInbox.php](../../modules/notifications/Notifications/src/Application/Crisis/DeliverCrisisInbox.php) via [DeliverCrisisInboxCommand.php](../../modules/notifications/Notifications/src/Presentation/Console/DeliverCrisisInboxCommand.php) (`notifications:deliver-crisis-inbox {--limit=20}`)
  - Manual moderation crisis inbox: [DeliverManualCrisisInbox.php](../../modules/notifications/Notifications/src/Application/Crisis/DeliverManualCrisisInbox.php) via [DeliverManualCrisisInboxCommand.php](../../modules/notifications/Notifications/src/Presentation/Console/DeliverManualCrisisInboxCommand.php) (`notifications:deliver-manual-crisis-inbox {--limit=20}`)
  - Schedule ([NotificationsServiceProvider.php](../../modules/notifications/Notifications/src/NotificationsServiceProvider.php)): both run `everyMinute()->withoutOverlapping()`.

### Crash Window & Auto-Retry Semantics
- Both workers read `carrier_intents` rows in `state IN ('pending', 'uncertain')` (scoped by their `(consumer_key, kind)`).
- Read-only owner IO (`CrisisStakeholderReader` / `ManualCrisisStaffAudience` and `ContactDirectory`) runs strictly outside SQL locks and transactions.
- One short local `DB::transaction` locks the row (`WHERE state IN ('pending', 'uncertain') FOR UPDATE`), writes in-app `notifications` rows (using deterministic UUIDv5 `edufy:moderation-crisis:<key>:<recipient>` via `firstOrCreate` for manual crisis), publishes `CrisisInboxDelivered` (for AI crisis), and sets `carrier_intents.state = 'confirmed'`.
- If owner IO fails or a SQL commit ACK is lost, the catch block updates only `WHERE state IN ('pending', 'uncertain')` to `uncertain` (never downgrading `confirmed`) and logs `notifications.crisis.inbox_unresolved` or `notifications.manual_crisis.inbox_unresolved`.
- Both `pending` and `uncertain` rows auto-retry on subsequent ticks.

### Detection & Operator Response
- **Detection:** Alert on non-zero command exit (`self::FAILURE` whenever `unresolved > 0`), `notifications.crisis.inbox_unresolved` / `notifications.manual_crisis.inbox_unresolved` warning logs, and `carrier_intents` backlog age/count in `pending` or `uncertain`.
- **Retry starvation check:** Batches are capped at `1..100` (default `20`), ordered by `state, created_at, id` (AI crisis) or `created_at, id` (manual crisis). Permanently failing oldest rows (e.g., missing mandatory `legal_representative` proof, missing staff audience, or `ContactDirectory` refusal) can starve newer deliveries.
- **Recovery steps:**
  1. Inspect failing `event_id` and exception class in logs.
  2. Restore upstream Identity/School availability or resolve missing mandatory recipient/contact records.
  3. Drain backlog manually if needed:
     ```bash
     php apps/notifications/artisan notifications:deliver-crisis-inbox --limit=100
     php apps/notifications/artisan notifications:deliver-manual-crisis-inbox --limit=100
     ```

---

## 2. External Notification Delivery

- **Worker:** [ExternalIntentMachine.php](../../modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php) via [RelayExternalIntentsCommand.php](../../modules/notifications/Notifications/src/Presentation/Console/RelayExternalIntentsCommand.php) (`notifications:relay-external-intents {--limit=100}`).
- **Schedule:** Runs `everyMinute()->withoutOverlapping()` in [NotificationsServiceProvider.php](../../modules/notifications/Notifications/src/NotificationsServiceProvider.php).

### Crash Window & Concurrency Fence
- `ExternalIntentMachine::relay()` scans `notification_external_intents` in `state IN ('pending', 'submitting')` (ordered by `id`, max `100`).
- For each intent, it acquires a per-intent PostgreSQL session advisory lock (`pg_try_advisory_lock(hashtextextended(id, 5101))`) across network calls with no open SQL transaction, releasing in `finally` (or automatically on disconnect). Contended rows are skipped so slow live provider calls are never mistaken for crashed workers.
- If a worker acquires the lock and observes `state = 'submitting'`, `reconcile()` queries `$this->provider->status($key)` for each `submitting` recipient (`accepted -> confirmed`, `rejected -> failed`, `absent -> pending`, unknown/other -> `operator_needed`).

### Detection & Operator Response
- **Critical alerting rule:** `notifications:relay-external-intents` **always exits `0` (`self::SUCCESS`)**, even when intents enter `operator_needed`, `uncertain`, or `failed`. Alert directly on `notification_external_intents` rows where `state IN ('operator_needed', 'uncertain')`, aged `submitting` rows, or unexpected `failed` spikes.
- **Terminal / operator states:**
  - `operator_needed` (`reason = 'missing_recipient_state'`): `submitting` row had empty `recipient_results` and either `count(recipient_ids) !== 1` or missing `provider_key`.
  - `operator_needed` (from `reconcile()`): provider `status()` returned an unknown or non-terminal response.
  - `uncertain` (from `deliver()`): provider `submit()` returned an unknown/ambiguous response; auto-retry halts to prevent duplicate external sends.
- **Recovery steps:**
  1. Query `notification_external_intents` (`id`, `caller_service`, `delivery_key`, `provider_key`, `recipient_results`, `state`, `reason`).
  2. Check actual delivery state at the external provider using `provider_key` / per-recipient `key`.
  3. Never blindly reset `uncertain` or `operator_needed` rows to `pending` without confirming the provider did not accept the message.

---

## 3. Biometric Consent Revocation & AI Partition Maintenance

- **Workers & Commands:**
  - Runtime worker: [ApplyBiometricConsentRevocations.php](../../modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php) via [ApplyConsentRevocationsCommand.php](../../modules/ai/AiCore/src/Presentation/Console/ApplyConsentRevocationsCommand.php) (`ai:consents:apply`, scheduled `everyMinute()->withoutOverlapping()` in [AiCoreServiceProvider.php](../../modules/ai/AiCore/src/AiCoreServiceProvider.php))
  - Operator reconciliation: [ReconcileConsentRevocationsCommand.php](../../modules/ai/AiCore/src/Presentation/Console/ReconcileConsentRevocationsCommand.php) (`ai:consents:reconcile`)
  - Partition maintenance: [EnsureTaskPartitions.php](../../modules/ai/AiCore/src/Application/Maintenance/EnsureTaskPartitions.php) via [EnsureAiPartitionsCommand.php](../../modules/ai/AiCore/src/Presentation/Console/EnsureAiPartitionsCommand.php) (`ai:ensure-partitions`)

### Crash Window & Concurrency Fence
- Both `execute()` (`ai:consents:apply`) and `reconcile()` (`ai:consents:reconcile`) acquire one shared pinned-session PostgreSQL advisory lock (`ApplyBiometricConsentRevocations::LOCK_CLASS_ID`, `ApplyBiometricConsentRevocations::LOCK_OBJ_ID`) across owner IO and guarded `carrier_intents` updates. Every `carrier_intents` mutation (`claim`, `confirm`, `uncertain`) is fenced directly in SQL (`pg_backend_pid()` and `pg_locks` check for the held session advisory lock) in addition to pinned-session checks, failing closed (`RuntimeException`) on lock contention, lost lock, or session reconnect.
- `ai:consents:apply` processes up to 20 `pending` rows (`kind = 'ai.biometric_consent.revoked'`, `consumer_key = 'ai.biometric_consent'`). On owner outage or worker crash during enforcement, rows stay `submitting` or move to `uncertain` (logging `ai.biometric_consent.unresolved`) and are **never auto-replayed**.

### Detection & Explicit-ID Reconciliation
- **Detection:** `ai:consents:apply` exits non-zero (`self::FAILURE`) whenever `unresolved > 0` (`state IN ('submitting', 'uncertain', 'failed')`) or on lock contention/session loss. **Monitor `ai:consents:apply` exit status separately from the `artisan schedule:run` heartbeat** so unresolved consent work is surfaced immediately.
- **Reconcile explicit IDs (1–20 UUIDs, no bulk sweep):**
  ```bash
  php apps/ai/artisan ai:consents:reconcile \
    --id=<carrier-intent-uuid> \
    --reason="Identity recovered after transient outage" \
    --operator="<operator-id>"
  ```
  - Validates the entire batch (`kind`, `consumer_key`, `state IN ('submitting', 'uncertain')`, non-empty `--reason` <= 500 chars) before acquiring the lock or enforcing any row.
  - Under the shared advisory lock, runs `InteractiveConsentGate::enforceActive()` outside SQL transactions, verifies the pinned session PID, and atomically updates `carrier_intents` to `confirmed` alongside a durable `carrier_audit` row (`action = 'ai.biometric_consent.reconciled'`). If the audit write fails, the transaction rolls back and the row stays `uncertain`.
  - Exits `0` only when `failed === 0`.
- **Handling `failed` rows:** `ai:consents:reconcile` rejects `state = 'failed'` rows during pre-validation and prints `failed_rows` in its summary. For any `failed` row, verify current consent status in Identity and active `ai_sessions.realtime_media_mode` in AI before manual operator resolution.

### Recurring AI Partition Maintenance (`ai_maintenance`)
- `ai:ensure-partitions` is excluded from the runtime `ai` scheduler because `ai_runtime` lacks DDL ownership (`permission denied` / `must be owner`).
- Run at rollout and on a recurring weekly maintenance cron (with failure alerting) under `ai_maintenance`; `ai:ensure-partitions` provisions weekly `ai_task_payloads` partitions for the current week plus 4 weeks ahead (`EnsureTaskPartitions::HORIZON_WEEKS = 4`):
  ```bash
  php tools/bin/db maintenance ai ai:ensure-partitions
  ```
