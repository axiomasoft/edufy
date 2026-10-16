# Billing — паспорт модуля

**Registry:** `Billing` · `billing` · `Billing\` · `modules/commerce/Billing/src/`

**Registry dependencies:** `Platform`, `Identity`

## Назначение

Subscriptions, entitlements, AI-credit ledger, invoices, payments and reconciliation.

## Термины

- Credit entry is immutable ledger evidence; balance is derived from the chain.
- Entitlement is a current permission derived from product/payment state.

## Данные

Owns `bil_*` tables.

## Публичные порты

`modules/commerce/Billing/src/Contracts/`; key ports: `CreditLedger`, `CreditGate`,
`EntitlementPort`, `CreditAccountResolver` and `PaymentProviderPort`.

## Зависимости

Uses Platform and Identity Contracts; owns the Tariffler package adapter.

## Инварианты

- Ledger writes are append-only and sequenced.
- One AI run consumes credits at most once.
- Payment/webhook replay is idempotent.

## Точки входа

`modules/commerce/Billing/src/BillingServiceProvider.php`, payment webhooks, ledger services
and reconciliation jobs.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Billing`.

## School credit activity wire reads (C4.2)

`credit_account_resolver.resolve` serves an explicit school subject matching its
envelope. `credit_ledger_query.entries_for` returns bounded pages (1..500) of
that school's immutable ledger, with a frozen through_seq frontier and next
after_seq marker. Financial rows stay in the Commerce store; its current
logical school/account binding is checked for every page before reading.
No consumer SQL or collection/callback object crosses the boundary. Other
contours of this draft resolver are not implemented by this school endpoint.
