# Government — паспорт модуля

**Registry:** `Government` · `gov` · `Government\` · `modules/government/Government/src/`

**Registry dependencies:** `Journal`, `Platform`, `Identity`, `Files`, `SchoolOrg`, `Contingent`, `Analytics`

## Назначение

Country/region/ministry hierarchy, ministry staff authority, school jurisdiction history
and privacy-filtered government read models.

## Термины

- Jurisdiction is time-bounded ministry authority over a school.
- Ministry view is a filtered aggregate, not direct access to school/person tables.

## Данные

Owns registry-listed `org_*` government tables, ministry staff tables and `gov_*` projections.

## Публичные порты

`modules/government/Government/src/Contracts/`; `MinistryJurisdiction`,
`MinistryVisibilityTarget`, `MinistrySeeLevel` and `MinistryVettingProcess`.

## Зависимости

Uses declared Platform, Identity, Files, SchoolOrg, Contingent and Analytics Contracts.
Files owns private documentary attachments; Contingent supplies the prescreen port.

## Инварианты

- Jurisdiction history is temporal and non-overlapping.
- Ministry views expose no direct PII and apply suppression/visibility levels.
- Government writes only its registry-owned tables.
- FSM-23 approvals atomically create bounded, verified ministry membership, audit and outbox.
- Renewal preserves closed history; expiry is enforced on every authorization request and by the nightly job.

## Точки входа

`modules/government/Government/src/GovernmentServiceProvider.php`, jurisdiction readers,
ministry access policies and snapshot/projection jobs.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Government`.
