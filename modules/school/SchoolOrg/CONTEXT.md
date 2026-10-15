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

## C4.2 membership boundary

School serves the existing Contingent membership reader through four
`school.school_membership_reader.*` HTTP queries. The directory is a platform
selector; facts and staff lists require the explicit school tenant. Identity
parent links remain owner facts, scripted explicitly in component tests.
Run scoped tests with `php tools/bin/test school SchoolMembershipWireTest`.

The existing MembershipPermissionReader also serves
`school.school_permission_reader.role_for/actor_ids_for` (C4.2). These school-scoped
queries return current granting role or staff IDs using the existing semantic
permissions. They do not authenticate the caller's end user or authorize a new
protected effect by themselves. The acting owner must validate its principal.
