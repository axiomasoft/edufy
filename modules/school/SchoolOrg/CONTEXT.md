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
This includes `org_school_census_generation`, the `org_school_census_bump` and
`org_school_census_custody` functions, the `org_school_census_mutation` trigger on
`org_schools`, and the `org_school_census_custody` / `org_school_census_truncate`
triggers on the generation table. Their ownership is source-declared from
`2026_10_28_030000_create_org_school_census_generation.php`; it does not assert
installation or grant clients direct SQL access.

## Публичные порты

`modules/school/SchoolOrg/src/Contracts/`; key readers include `SchoolReader`,
`SchoolClassReader`, `ScheduleSource`, `ClassTeachingReader` and `TerritoryReader`.
The owner HTTP query `school.tenants.census` pages the school directory with a
generation-bound proof. A census proof does not authorize lifecycle effects.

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

## Membership boundary

School serves the existing Contingent membership reader through four
`school.school_membership_reader.*` HTTP queries. The directory is a platform
selector; facts and staff lists require the explicit school tenant. Identity
parent links remain owner facts, scripted explicitly in component tests.
Run scoped tests with `php tools/bin/test school SchoolMembershipWireTest`.

The existing MembershipPermissionReader also serves
`school.school_permission_reader.role_for/actor_ids_for`. These school-scoped
queries return current granting role or staff IDs using the existing semantic
permissions. They do not authenticate the caller's end user or authorize a new
protected effect by themselves. The acting owner must validate its principal.

## Local command outcomes

The shared School wire kernel uses the accepted PostgreSQL registry over
`org_wire_commands`. Only the four existing Contingent membership commands
are bound mutations. The namespace is authenticated caller + operation UUID;
the canonical input hash and service authority binding protect replay. Outcomes
and local membership SQL commit together. Terminal outcomes are immutable,
retained for at least seven days, and never automatically deleted; downgrade
refuses any retained row, including pending custody. The four endpoints do not
introduce a pending protocol. Queries and unbound catalog commands gain no
implementation from the registry. DDL proof uses a separate application class:
`php tools/bin/test school SchoolCommandMigrationTest`.
