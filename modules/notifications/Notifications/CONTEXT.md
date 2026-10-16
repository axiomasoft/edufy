# Notifications — паспорт модуля

**Registry:** `Notifications` · `notify` · `Notifications\` · `modules/notifications/Notifications/src/`

**Registry dependencies:** `Identity`, `Journal`, `Platform`, `Clubs`

## Назначение

Notification categories, preferences, delivery channels/digests and mandatory crisis floor.

## Термины

- Delivery intent is durable channel work derived from a notification.
- Crisis floor is the minimum notification behavior that user preferences cannot disable.

## Данные

Owns `ntf_*`, `notifications` and `notification_delivery_intents`.

## Публичные порты

`modules/notifications/Notifications/src/Contracts/`; `NotificationBus`, `ChannelDriver`,
`PreferenceResolver`, `CategoryRegistry` and delivery/category DTOs. Module owners declare
`Infrastructure\Notifications\RegisterCategories` implementing `CategoryRegistrar`; the
Notifications migration invokes these registrars through the table-owning facade.
New keys use `CategoryKey`, while the twelve starter enum cases remain compatible.
Category rows control activity, defaults, allowed channels and mandatory floors.
Emission derives the producer from an owned source class or the event registry; it
checks the category owner before creating notifications or delivery intents. It also implements Contingent's
`TransferNotifier` reverse port as the exact documented adapter.

## Зависимости

Uses declared Contracts and documented versioned producer events. It does not read
Contingent tables or broaden the reverse-port exception.

## Инварианты

- Recipient and school scope are validated before a row is created.
- Inbox replay does not duplicate event-addressed notifications.
- Crisis-floor delivery cannot be disabled below the mandatory minimum.

## Точки входа

`modules/notifications/Notifications/src/NotificationsServiceProvider.php`, `Notify`, channel/digest jobs,
event routing listener and the Contingent transfer adapter.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Notifications`. The P4.2 transfer
consumer contract is also selected once by `MODULE=Contingent INCLUDE_CONSUMERS=1`.

C4.2 owner-approved notifications.crisis.inbox_delivered E1 schema declares
source event/crisis/student, explicit school scope, bounded confirmed parent IDs
and inapp-only inbox persistence. Schema validation is implemented; native effect
and AI receipt consumer are separate pending work. This never means human read
or push/SMS/email delivery. inbox_recorded_at is recorded inside the atomic
owner transaction; the receipt becomes publishable only when that transaction commits.
