# Tutoring — паспорт модуля

**Registry:** `Tutoring` · `tutoring` · `Tutoring\` · `modules/content/Tutoring/src/`

**Registry dependencies:** `Platform`, `Identity`, `Billing`, `Library`, `AiCore`

## Purpose

B2C tutoring/course boundary and live/video lesson orchestration; AI sessions and
knowledge state remain owned by AiCore.

### Статус

`structure_ready`; `behavior_status=skeleton_not_implemented`. No served operations and no wire boundary of its own (merged into the content cell; `learning.capabilities.discover` removed via ADR-007 cutover). Foreign ports (Identity/Commerce/Content/Ai) bound to unavailable adapters.

## Ubiquitous language

- Tutoring session is the commercial learning interaction; AI session is an AiCore concern.

## Owner

`content` — content-learning

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- B2C tutoring data is isolated from school tenancy where specified.
- Entitlement and billing checks precede paid session effects.
- Tutoring does not write AiCore-owned knowledge/session tables.

## Owned data

Owns `tut_*`, `crs_*` and `lsn_*` except `lsn_assignments`; does not own AiCore session/map tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

—

нет данных на 2026-10-28

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `commerce.entitlements.check` (`commerce`): `Tutoring\Application\Ports\Commerce\EntitlementReader::isEntitled`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform, Identity, Billing, Library and AiCore Contracts; Loqum is accessed only through AiCore.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/content/Tutoring/src/Contracts/` currently contains no stable public port beyond its placeholder.

**Точки входа.** `modules/content/Tutoring/src/TutoringServiceProvider.php` and tutoring/course application services.

## Tests

Canonical host runner: `php tools/bin/test content [filter]`.

Verified native C3.2 receipts establish the following skeleton scope:

- C3.2#1 (`cnd-20261017T104108Z-4a8cbd`): independent boot (3 tests / 8 assertions),
  component checks (7 / 44), cold/cached discovery and production testing-credential
  denial. The component run used the former learning service runtime LOGIN, with 0 Tutoring domain
  migrations and 7 chassis migrations.
- C3.2#2 (`cnd-20261017T105149Z-644b93`):
  `php tools/bin/test content ForeignPortsUnavailableTest` passed (4 / 28),
  checking exact unavailable metadata for all four foreign ports and refusal
  before SQL or HTTP.
- C3.2#3 (`cnd-20261017T110012Z-0e4154`):
  `php tools/bin/test commerce CourseListingGateTest` passed for Marketplace
  (3 / 7). Missing Learning course capability remains explicitly blocked;
  positive named CourseReader fixtures do not establish actual course publication.

`TutorSessionEconomyTest` remains deferred (`pending:cross-owner.runtime-scenario-acceptance`). Filtered Billing
`no-tests` / exit 3 remains NOT RUN. No tutoring/university product is implemented.
These receipts support `structure_ready` and `behavior_status=skeleton_not_implemented`
only; independent review and mandatory original-closing `--full` remain
required. Original iteration and full C/D acceptance are not claimed here.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
