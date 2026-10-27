# Analytics — паспорт модуля

**Registry:** `Analytics` · `analytics` · `Analytics\` · `modules/school/Analytics/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Journal`, `Clubs`, `Tutoring`, `AiCore`, `Moderation`, `Showcase`, `Billing`

## Назначение

Read models for parent digests, school/director analytics and dashboard boundaries.

## Термины

- Read model is a derived projection; it does not own source-domain writes.
- Suppression hides small cohorts or sensitive slices before exposure.

## Данные

Owns `jrn_parent_digest`, `jrn_school_analytics_daily`, `parent_dashboards` and
`jrn_school_fact_publications`. The publication table belongs to Analytics even
though it shares Journal's `jrn_` prefix.

## Публичные порты

`modules/school/Analytics/src/Contracts/` currently has no stable public interface beyond its placeholder;
source access is through producer Contracts.

## Зависимости

Consumes the registry-declared source Contracts; it does not write producer tables.

## Инварианты

- Projections are school-scoped and incrementally idempotent.
- Small-cohort/PII suppression occurs before government or dashboard exposure.

## Точки входа

`modules/school/Analytics/src/AnalyticsServiceProvider.php`, projection jobs and read-model services.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Analytics`.

## Commerce credit activity

SCHOOL_COMMERCE_URL/_CREDENTIAL selects consumer-owned account and ledger
readers. BillingSource keeps its existing calculation and streams typed owner
entries through the local iterable port. Pages are capped, their sequence
frontier is stable, and account/time/cursor mismatches or any later failure
abort the calculation. No partial percentage is returned. Only resolve and
entriesFor are consumed; unused checkpoint/ledger mutation-adjacent copies
were retired. Missing configuration stays named unavailable.

Prepared Billing owner reads use `analytics.billing`: `SCHOOL_BILLING_ENABLED`
defaults to false, preserving the legacy `SCHOOL_COMMERCE_*` readers. An explicit
true selects `HttpCreditLedger` for both local ports, using only
`SCHOOL_BILLING_URL` and `SCHOOL_BILLING_CREDENTIAL`, with caller `school`, owner
`commerce`, and exactly `commerce.credit_accounts.resolve` / `commerce.ledger.read`.
The school-owned `school.billing.consumer` capability must be available in
ServiceCatalog; the shipped declaration remains unavailable. Invalid opt-in or
missing approval fails closed without falling back to legacy credentials.
Only local/testing can opt in while P4.10 ACCEPT is absent; production/staging
are blocked even with a flag and available fixture approval. No owner grants
or production data are activated. SchoolAnalyticsJob reads sources before its
local write transaction; the shared wire guard also refuses calls in a transaction.


## Government historical facts (static review, 2026-10-16)

A closed calendar day or an existing projection row does not attest complete
history. Daily missing rows are missing; existing daily and temporal count feeds
remain partial until owner coverage is available. Daily enrollment/employment
counts use the known intervals on the requested day, and class counts use that
academic year. Current active flags no longer substitute for historical facts.
Incomplete history stays explicit through the Government consumer and projection.
