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

## School credit activity wire reads

`credit_account_resolver.resolve` serves an explicit school subject matching its
envelope. `credit_ledger_query.entries_for` returns bounded pages (1..500) of
that school's immutable ledger, with a frozen through_seq frontier and next
after_seq marker. Financial rows stay in the Commerce store; its current
logical school/account binding is checked for every page before reading.
No consumer SQL or collection/callback object crosses the boundary. Other
contours of this draft resolver are not implemented by this school endpoint.


## Reservation custody (static review, 2026-10-16)

Commerce resolves `school:<uuid>` using its own account holder mapping; ambiguous
or absent holders refuse. The reservation stores the opaque account UUID.
An expired lease stops new dispatch eligibility but never frees held funds.
Every unsettled reserved/expired hold participates in all ledger debit checks
under the same account row lock. Known capture/release can settle after expiry;
monthly grant expiry retires only unencumbered credits. Capture retires its hold
and writes the ledger in one local transaction. Used reservations refuse schema
rollback so their operation references and money history survive.

Actual runtime concurrency and AI-to-Commerce HTTP tests cover these invariants.
Worker renew/reconciliation integration and holder-specific admission authority
remain open. A service bearer alone is not evidence of holder
permission; the account-reference repair does not certify that separate boundary.


Commerce reservation commands now use `bil_wire_commands` via the shared atomic
PostgreSQL registry. Current authority precedes its per-operation transaction;
lookup, local money effect, response validation and outcome commit together.
SQL flows through guarded DB callbacks. Restart, renewal replay, write rollback,
lost ACK, actual post-commit process kill and concurrent runtime workers are
proved. A used command store refuses downgrade. Retention is a minimum; unresolved
records are not automatically deleted. This guarantee requires SQL-enabled handlers;
old process-memory workers must be drained for rollout/rollback. Holder admission authority and
worker renewal remain open; other owners’ durable command registries are separate pending work.
