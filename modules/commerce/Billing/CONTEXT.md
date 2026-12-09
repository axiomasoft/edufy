# Billing — паспорт модуля

**Registry:** `Billing` · `billing` · `Billing\` · `modules/commerce/Billing/src/`

**Registry dependencies:** `Platform`, `Identity`

## Purpose

Subscriptions, entitlements, AI-credit ledger, invoices, payments and reconciliation.

## Ubiquitous language

- Credit entry is immutable ledger evidence; balance is derived from the chain.
- Entitlement is a current permission derived from product/payment state.

## Owner

`commerce` — commerce

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Ledger writes are append-only and sequenced.
- One AI run consumes credits at most once.
- Payment/webhook replay is idempotent.

### School credit activity wire reads

`credit_account_resolver.resolve` serves an explicit school subject matching its
envelope. `credit_ledger_query.entries_for` returns bounded pages (1..500) of
that school's immutable ledger, with a frozen through_seq frontier and next
after_seq marker. Financial rows stay in the Commerce store; its current
logical school/account binding is checked for every page before reading.
No consumer SQL or collection/callback object crosses the boundary. Other
contours of this draft resolver are not implemented by this school endpoint.

### Reservation custody (static review, 2026-10-16)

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

## Owned data

Owns `bil_*` tables.

<!-- generated:contracts -->
## Public commands

- `commerce.billing_profiles.upsert`
- `commerce.payments.reconcile`
- `commerce.reservations.capture`
- `commerce.reservations.release`
- `commerce.reservations.renew`
- `commerce.reservations.reserve`
- `commerce.reservations.reserve_v2`

## Public queries

- `commerce.billing_profiles.read`
- `commerce.credit_accounts.resolve`
- `commerce.documents.list`
- `commerce.entitlements.check`
- `commerce.entitlements.check_many`
- `commerce.ledger.read`
- `commerce.reservations.budget_preview`
- `commerce.reservations.status`
- `commerce.reservations.status_v2`

## Published events

- `billing.balance.low`
- `billing.burn.threshold`
- `billing.chain.break`
- `billing.invoice.issued`
- `billing.overage.billed`
- `billing.reservation.expired`

## Consumed contracts

- `platform.settings.snapshot_v2` (`platform`): `Billing\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform and Identity Contracts; owns the Tariffler package adapter.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/commerce/Billing/src/Contracts/`; key ports: `CreditLedger`, `CreditGate`,
`EntitlementPort`, `CreditAccountResolver` and `PaymentProviderPort`.

**Точки входа.** `modules/commerce/Billing/src/BillingServiceProvider.php`, payment webhooks, ledger services
and reconciliation jobs.

## Tests

Run `tools/bin/suite commerce Billing <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Billing --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
