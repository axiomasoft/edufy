# Analytics — паспорт модуля

**Registry:** `Analytics` · `analytics` · `Analytics\` · `modules/school/Analytics/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Journal`, `Clubs`, `Tutoring`, `AiCore`, `Moderation`, `Showcase`, `Billing`

## Purpose

Read models for parent digests, school/director analytics and dashboard boundaries.

## Ubiquitous language

- Read model is a derived projection; it does not own source-domain writes.
- Suppression hides small cohorts or sensitive slices before exposure.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Projections are school-scoped and incrementally idempotent.
- Small-cohort/PII suppression occurs before government or dashboard exposure.

### Commerce credit activity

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

### Government historical facts (static review, 2026-10-16)

A closed calendar day or an existing projection row does not attest complete
history. Daily missing rows are missing; existing daily and temporal count feeds
remain partial until owner coverage is available. Daily enrollment/employment
counts use the known intervals on the requested day, and class counts use that
academic year. Current active flags no longer substitute for historical facts.
Incomplete history stays explicit through the Government consumer and projection.

## Owned data

Owns `jrn_parent_digest`, `jrn_school_analytics_daily` and
`jrn_school_fact_publications`. The publication table belongs to Analytics even
though it shares Journal's `jrn_` prefix.

Таблицы (owns_tables карточки модуля): `jrn_parent_digest`, `jrn_school_analytics_daily`, `jrn_school_fact_publications`.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `school.facts.read`

## Published events

- `analytics.school_facts.published`

## Consumed contracts

- `ai.at_risk_students_reader.count_below_threshold` (`ai`): `Analytics\Application\Ports\Ai\AtRiskStudentsReader::countBelowThreshold`
- `ai.parent_digest_artifact_reader.for_task` (`ai`): `Analytics\Application\Ports\Ai\ParentDigestArtifactReader::forTask`
- `commerce.credit_accounts.resolve` (`commerce`): `Analytics\Application\Ports\Commerce\CreditAccountResolver::resolve`
- `commerce.ledger.read` (`commerce`): `Analytics\Application\Ports\Commerce\CreditLedgerQuery::entriesFor`
- `identity.guardianship.read` (`identity`): `Analytics\Application\Ports\Identity\ParentRelationshipReader::parentsForStudents`
- `moderation.case_status.read` (`moderation`): `Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader::openReportCount`
- `platform.settings.snapshot_v2` (`platform`): `Analytics\Application\Ports\Platform\SettingsPort::resolveMany`
- `public.enrollment_funnel_reader.pending_request_count` (`public`): `Analytics\Application\Ports\Public\EnrollmentFunnelReader::pendingRequestCount`
<!-- /generated:contracts -->

**Зависимости.** Consumes the registry-declared source Contracts; it does not write producer tables.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/school/Analytics/src/Contracts/`; key ports: `AuthoritativeSchoolFacts`, `AuthoritativeSchoolFactsAuthority`, `GovernmentSchoolFacts`, `GovernmentSchoolFactsFeed` and `SchoolFactsPublication`.

**Точки входа.** `modules/school/Analytics/src/AnalyticsServiceProvider.php`, projection jobs and read-model services.

## Tests

Run `tools/bin/suite school Analytics <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Analytics --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
