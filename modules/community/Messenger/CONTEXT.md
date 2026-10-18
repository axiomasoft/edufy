# Messenger — паспорт модуля

**Registry:** `Messenger` · `messenger` · `Messenger\` · `modules/community/Messenger/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Moderation`, `Social`, `Clubs`

## Назначение

School messaging policy, channels, holding queue and Social-event bridge over Chatom.

## Термины

- Messenger gate is the host policy check performed before Chatom operations.
- Held message awaits moderation resolution and is not visible as delivered content.

## Данные

Owns `msg_*` policy/meta/holding/bridge tables declared by the module map.

## Публичные порты

`modules/community/Messenger/src/Contracts/`; `MessengerPort`, channel/message references
and gate decision types.

## Зависимости

Uses declared Contracts and owns the Chatom adapter.

## Инварианты

- Policy and prescreen run before message persistence/publication.
- Bridge replay is idempotent.
- Package routes remain closed outside the owning facade.

## Точки входа

`modules/community/Messenger/src/MessengerServiceProvider.php`, messenger facade,
holding queue and bridge inbox handlers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Messenger`.


Production rejects fake driver selection and every direct fake operation before
any state, reference or counter mutation (`production_fake_forbidden`). Testing
fixtures remain available. The external-delivery obligation (F17) remains open;
this refusal does not certify delivery.
