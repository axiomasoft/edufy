# Notifications — паспорт модуля

**Registry:** `Notifications` · `notify` · `Notifications\` · `modules/notifications/Notifications/src/`

**Registry dependencies:** `Identity`, `Journal`, `Platform`, `Clubs`

## Назначение

Notification categories, preferences, delivery channels/digests and mandatory crisis floor.

## Термины

- Delivery intent is durable channel work derived from a notification.
- Crisis floor is the minimum notification behavior that user preferences cannot disable.
- Additional intent producer is an exact service authorized by the category owner's
  immutable catalog for HTTP intent submission. It does not own the category or
  acquire event emission rights. The only current declaration is AI crisis → School,
  preserving the historical bearer-authenticated School HTTP route.

## Данные

Owns `ntf_*`, `notifications` and `notification_delivery_intents`.

## Публичные порты

`modules/notifications/Notifications/src/Contracts/`; `NotificationBus`, `ChannelDriver`,
`PreferenceResolver`, `CategoryRegistry` and delivery/category DTOs. Module owners declare release JSON in `contracts/<service>/notifications/v1/categories.json`;
`notifications:catalog:sync` updates the owner-local projection after migrations and before HTTP/workers switch.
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

Owner-approved notifications.crisis.inbox_delivered E1 schema declares
source event/crisis/student, explicit school scope, bounded confirmed parent IDs
and inapp-only inbox persistence. Schema validation and native effects are implemented; AI receipt application remains pending. This never means human read
or push/SMS/email delivery. inbox_recorded_at is recorded inside the atomic
owner transaction; the receipt becomes publishable only when that transaction commits.

Native crisis routing keeps the pinned `notify.route_event` consumer key. Its
crisis branch returns a scoped carrier intent before the still-closed generic
route. Three UUIDs encode the explicit school/student/crisis operation reference
within the existing carrier key; no transcript or claimed recipient crosses it.
`notifications:deliver-crisis-inbox` resolves current legal representatives via
Identity/School and checks current canonical in-app contacts outside SQL locks.
It commits every required native inbox row, E1 receipt and intent confirmation
atomically. Missing parents, owner outage, revoked/merged contacts or invalid
scope retain unresolved work; confirmed local commits survive lost ACKs. A retry
never repeats a confirmed effect. Preferences/digest and external drivers cannot
suppress or certify this mandatory native floor. An active `crisis` category
owned by `aicore` remains a required native configuration fact. General routing,
other Identity capabilities and external provider availability are not enabled.
Component tests use current owner contract facts and an explicit technical
publication fixture, not live AI/Identity/School or parent-read acceptance.


Native crisis integration is exercised from owning AI `CrisisContourTest`
through independent runtime apps and current Identity/School HTTP facts. Actual
relay publications on both sides establish the inbox/receipt round trip without
synthetic sender facts. Mandatory inapp remains enabled by schema while optional
channels are disabled. Revoked contacts retain uncertainty, recovery emits one
receipt and duplicates do not add inbox rows. g1143303540957 PASS; the proof uses
run-owned local resources, not production external delivery or human read.

Manual moderation crisis routing adds a separate `moderation.crisis.manual_required` branch on the existing `notify.route_event` consumer. The authenticated versioned producer event declares only the fixed `moderation_crisis` category owned by `moderation`, with an active mandatory inapp floor. This narrow declaration does not enable generic category registration/routing. `notifications:deliver-manual-crisis-inbox` reads current Identity→School admin/director IDs and canonical in-app contacts outside SQL transactions, then commits deterministic report/recipient inbox IDs and intent confirmation together. Missing audience/contact facts retain uncertainty without partial rows. Confirmed commits survive lost ACKs; no AI parent receipt or external delivery is emitted. Real four-owner tests cover both signals, duplicate delivery and current roster changes after revocation.

Current wire command handlers use an owner-local PostgreSQL registry. Current authorization precedes the command lock; local SQL effects, response validation and retained outcome commit together. Delivery/lifecycle workers perform their separate work outside this HTTP transaction. Runtime tests cover a new kernel/connection, body conflict, receipt write rollback and lost commit acknowledgement. The 30-day contract minimum is retained; used custody refuses destructive downgrade. This does not certify external provider acceptance or new end-user authority.

P4.7's runtime ownership policy reads optional `additional_intent_producers` from
the owner's category declaration. It still requires bearer/operation permission
and the active local projection with the canonical owner. Wildcards, unknown
services, duplicate grants and self grants fail release validation. Ordinary
category values and mandatory floors remain identical to the legacy declarations;
the additional HTTP grant is checked separately. Named tests prove a new
School/crisis submission, delivery despite disabled preferences/digest and replay,
alongside unrelated producer denial and strict event ownership. Consumer-local
envelopes use the single trusted registry emitter; no payload grants identity.
Legacy registrars, consumer CategoryRegistry ports and registry/module_catalog
remote operations are retired. Native delivery requires the release-synced floor
and never creates category rows.
