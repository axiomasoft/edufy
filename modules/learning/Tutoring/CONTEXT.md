# Tutoring — паспорт модуля

**Registry:** `Tutoring` · `tutoring` · `Tutoring\` · `modules/learning/Tutoring/src/`

**Registry dependencies:** `Platform`, `Identity`, `Billing`, `Library`, `AiCore`

## Назначение

B2C tutoring/course boundary and live/video lesson orchestration; AI sessions and
knowledge state remain owned by AiCore.

## Термины

- Tutoring session is the commercial learning interaction; AI session is an AiCore concern.

## Данные

Owns `tut_*`, `crs_*` and `lsn_*` except `lsn_assignments`; does not own AiCore session/map tables.

## Статус (C3.2)

`structure_ready`; `behavior_status=skeleton_not_implemented`. Served: `learning.capabilities.discover` only (product operations not_implemented). Foreign ports (Identity/Commerce/Content/Ai) bound to unavailable adapters.

## Публичные порты

`modules/learning/Tutoring/src/Contracts/` currently contains no stable public port beyond its placeholder.

## Зависимости

Uses Platform, Identity, Billing, Library and AiCore Contracts; Loqum is accessed only through AiCore.

## Инварианты

- B2C tutoring data is isolated from school tenancy where specified.
- Entitlement and billing checks precede paid session effects.
- Tutoring does not write AiCore-owned knowledge/session tables.

## Точки входа

`modules/learning/Tutoring/src/TutoringServiceProvider.php` and tutoring/course application services.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Tutoring`. Current expected result is
`NO TESTS`; owner `Tutoring`, reason "no attributed registered tests", P5 gap required.
