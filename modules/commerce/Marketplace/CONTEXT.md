# Marketplace — паспорт модуля

**Registry:** `Marketplace` · `marketplace` · `Marketplace\` · `modules/commerce/Marketplace/src/`

**Registry dependencies:** `Platform`, `Identity`, `Tutoring`, `Billing`, `Moderation`, `Contingent`, `Files`

## Назначение

Adult author profiles, listings, moderation submissions, purchases, live sessions
and author settlement ledger.

## Термины

- Listing publication is a moderated lifecycle.
- Author ledger is append-only settlement evidence.

## Данные

Owns `mkt_*` tables.

## Публичные порты

`modules/commerce/Marketplace/src/Contracts/`; key ports: `MarketplaceSettlement`,
`AuthorStanding`, `LiveConferenceProvider` and `LiveRecordingBoundary`.

## Зависимости

Uses registry-declared Contracts for identity, billing, moderation, contingent and files.

## Инварианты

- Author/buyer eligibility and premoderation precede commercial effects.
- Money records are append-only.
- School scope is not silently applied to the B2C marketplace perimeter.

## Точки входа

`modules/commerce/Marketplace/src/MarketplaceServiceProvider.php`, listing/purchase/live-session
application services and moderation adapters.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Marketplace`; the biometric
architecture boundary is explicitly Marketplace-owned.
