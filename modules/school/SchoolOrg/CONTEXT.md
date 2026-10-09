# SchoolOrg — паспорт модуля

**Registry:** `SchoolOrg` · `schoolorg` · `SchoolOrg\` · `modules/school/SchoolOrg/src/`

**Registry dependencies:** `Platform`, `Identity`

## Назначение

School organization core: schools, buildings, rooms, classes, groups, academic
years/terms, calendars, subjects and homeroom structure.

## Термины

- School is the tenant organization; class and group are academic structures inside it.
- Academic period is a school-owned calendar boundary used by schedules and journals.

## Данные

Owns the registry-listed `org_*` core tables, `edu_disciplines` and
`idt_class_subjects`; Clubs and Government exceptions remain foreign-owned.

## Публичные порты

`modules/school/SchoolOrg/src/Contracts/`; key readers include `SchoolReader`,
`SchoolClassReader`, `ScheduleSource`, `ClassTeachingReader` and `TerritoryReader`.

## Зависимости

Uses Platform tenancy/settings and Identity authority.

## Инварианты

- Organizational records are school-scoped.
- Foreign modules use typed readers/writers rather than SchoolOrg models.
- Registry exceptions override table-name prefixes.

## Точки входа

`modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`, school onboarding,
calendar/schedule sources and organization readers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=SchoolOrg`.
