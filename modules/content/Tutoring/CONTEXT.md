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

Run `tools/bin/suite content Tutoring <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Tutoring --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Skeleton module (`behavior_status=skeleton_not_implemented`): `ForeignPortsUnavailableTest` verifies fail-closed refusal on unconfigured foreign ports before SQL or HTTP.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
