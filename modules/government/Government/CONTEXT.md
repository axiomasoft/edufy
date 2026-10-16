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


## Static-review repairs (2026-10-16)

K2 approval replay checks current reviewer authority before receipt lookup.
Government derives the command hash from the object, operation, actor and
approval body; a supplied `request_hash` grants no identity. Receipt lookup is
bound to the specific operation. Generic wire replay remains separate (F04/F05).

Daily projections retain School's source metadata in `source_provenance` and
expose it through the ministry reader. Legacy rows without it remain missing;
a finished local generation never upgrades partial source history to complete.
The new provenance column refuses destructive downgrade once used. Government
worker fencing/pointers, real vetting boundaries and resumable Files export
remain open F08/F09/F11; this repair does not certify those protocols.

Vetting basis has an owner-local `basis_revision` (legacy/default zero). Each
resubmission advances it atomically with the documentary basis and resets the
prescreen. SQL rejects unversioned basis edits. Moderation receives that revision
with the existing snapshot/hash format; the adapter and local FSM reject results
for a different revision. A used revision refuses destructive schema downgrade.
Human-resolution delivery and Files actor/object prepare/K2 remain separate F08 work.

Files prepare authority for `ministry_staff_verification` is an authenticated
Files-only `government.visibility.check` callback. Its Government scope ID is
the verification's ministry ID; purpose is exactly `attachments.prepare`.
Only the current non-candidate platform reviewer of an in-review documentary
basis with stored completed prescreen is allowed; the response carries
`basis_revision`. This grants no download, replace, approval or membership.
Actor-bound input/prepare before locks and complete K2 integration remain F08 work.
