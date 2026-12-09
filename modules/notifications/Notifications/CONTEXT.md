# Notifications — паспорт модуля

**Registry:** `Notifications` · `notify` · `Notifications\` · `modules/notifications/Notifications/src/`

**Registry dependencies:** `Identity`, `Journal`, `Platform`, `Clubs`

## Purpose

Notification categories, preferences, delivery channels/digests and mandatory crisis floor.

## Ubiquitous language

- Delivery intent is durable channel work derived from a notification.
- Crisis floor is the minimum notification behavior that user preferences cannot disable.
- Additional intent producer is an exact service authorized by the category owner's
  immutable catalog for HTTP intent submission. It does not own the category or
  acquire event emission rights. The only current declaration is AI crisis → School,
  preserving the historical bearer-authenticated School HTTP route.

## Owner

`notifications` — notifications

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Recipient and school scope are validated before a row is created.
- Inbox replay does not duplicate event-addressed notifications.
- Crisis-floor delivery cannot be disabled below the mandatory minimum.

## Owned data

Owns `ntf_*`, `notifications` and `notification_delivery_intents`.

Таблицы (owns_tables карточки модуля): `notification_delivery_intents`, `notification_external_authorizations`, `notification_external_intents`, `notification_partition_steps`, `notifications`.

<!-- generated:contracts -->
## Public commands

- `notifications.intents.submit`

## Public queries

- `notifications.intents.status`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `community.realtime.publish_alert` (`community`): `Notifications\Application\Ports\Community\RealtimeAlertPort::publish`
- `identity.principal.resolve` (`identity`): `Notifications\Application\Ports\Identity\AccountReader::notificationRecipientIds`
- `platform.lifecycle_school_directory.read` (`platform`): `Notifications\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.partition_retention_port.account_groups` (`platform`): `Notifications\Application\Ports\Platform\PartitionRetentionPort::accountGroups`
- `platform.partition_retention_port.groups` (`platform`): `Notifications\Application\Ports\Platform\PartitionRetentionPort::groups`
- `platform.policy_intents.acquire` (`platform`): `Notifications\Application\Ports\Platform\PolicyIntents::acquire`
- `platform.policy_intents.read` (`platform`): `Notifications\Application\Ports\Platform\PolicyIntents::read`
- `platform.settings.snapshot_v2` (`platform`): `Notifications\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.actor_context.resolve` (`school`): `Notifications\Application\Ports\School\SchoolMembershipReader::schoolIds`
- `school.audience.resolve` (`school`): `Notifications\Application\Ports\Academy\ClubVettingAudienceReader::recipientIds`
- `school.audience.resolve` (`school`): `Notifications\Application\Ports\School\CrisisStakeholderReader::recipientUserIds`
- `school.audience.resolve` (`school`): `Notifications\Application\Ports\School\ManualCrisisStaffAudience::currentAdminIds`
- `school.parent_visibility.check` (`school`): `Notifications\Application\Ports\School\ParentVisibility::behavior`
- `school.parent_visibility.check` (`school`): `Notifications\Application\Ports\School\ParentVisibility::marks`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Contracts and documented versioned producer events. It does not read
Contingent tables or broaden the reverse-port exception.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/notifications/Notifications/src/Contracts/`; `NotificationBus`, `ChannelDriver`,
`PreferenceResolver`, `CategoryRegistry` and delivery/category DTOs. Module owners declare release JSON in `contracts/<service>/notifications/v1/categories.json`;
`notifications:catalog:sync` updates the owner-local projection after migrations and before HTTP/workers switch.

Realtime billing alerts use the Notifications-local `NOTIFICATIONS_BILLING_ALERT_RECIPIENTS` JSON directory.
Deploy verified recipient UUIDs under the matching tenant key (`platform:installation` or `school:<uuid>`).
Under each tenant, `credit` maps credit-account UUIDs to recipient arrays. Under `billium`, each seller reference
maps its billing account references to recipient arrays. Replace the directory when billing access changes.
Personal Billium references in the form `acct:<parent|student|tutor>:<uuid>` can resolve directly to their owner.

For an existing carrier catalog, provision the updated integration functions and use the Commerce maintenance
login to reconcile the three routes before enabling Notifications realtime processing.

```bash
php tools/bin/db reconcile-recipients commerce commerce commerce.order.paid 1 notify.route_event --apply
php tools/bin/db reconcile-recipients commerce commerce commerce.subscription.changed 1 notify.route_event --apply
php tools/bin/db reconcile-recipients commerce billing billing.invoice.issued 1 notify.route_event --apply
```
New keys use `CategoryKey`, while the twelve starter enum cases remain compatible.
Category rows control activity, defaults, allowed channels and mandatory floors.
Emission derives the producer from an owned source class or the event registry; it
checks the category owner before creating notifications or delivery intents. It also implements Contingent's
`TransferNotifier` reverse port as the exact documented adapter.

**Точки входа.** `modules/notifications/Notifications/src/NotificationsServiceProvider.php`, `Notify`, channel/digest jobs,
event routing listener and the Contingent transfer adapter.

## Tests

Run `tools/bin/suite notifications Notifications <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Notifications --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `notifications.crisis.inbox_delivered` (mandatory in-app crisis floor), `moderation.crisis.manual_required` routing (`notify.route_event`), `TransferConsumerContractTest`, and owner-local wire command registry (30-day outcome retention).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
