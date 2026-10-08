# Showcase — паспорт модуля

**Registry:** `Showcase` · `showcase` · `Showcase\` · `Modules/Showcase/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Social`, `Contingent`, `Files`

## Назначение

Public school pages/news and enrollment lead/funnel surfaces.

## Термины

- Public news is a Showcase-owned projection from an explicitly promoted Social item.

## Данные

Owns `pub_*` tables.

## Публичные порты

`Modules/Showcase/src/Contracts/`; `ShowcaseWriter` and `EnrollmentFunnelReader`.

## Зависимости

Uses registry-declared Contracts for school, promotion, contingent and files.

## Инварианты

- Only explicitly promoted and permitted content becomes public.
- Public requests do not bypass enrollment authorization.

## Точки входа

`Modules/Showcase/src/ShowcaseServiceProvider.php`, public writers/readers and enrollment FSM.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Showcase`.
