# SchoolOrg — паспорт модуля

**Registry:** `SchoolOrg` · `schoolorg` · `SchoolOrg\` · `modules/school/SchoolOrg/src/`

**Registry dependencies:** `Platform`, `Identity`

## Purpose

School organization core: schools, buildings, rooms, classes, groups, academic
years/terms, calendars, subjects and homeroom structure.

## Ubiquitous language

- School is the tenant organization; class and group are academic structures inside it.
- Academic period is a school-owned calendar boundary used by schedules and journals.

## Owner

`school` — school-core

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Organizational records are school-scoped.
- Foreign modules use typed readers/writers rather than SchoolOrg models.
- Registry exceptions override table-name prefixes.

### Membership boundary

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

## Owned data

Owns the registry-listed `org_*` core tables, `edu_disciplines` and
`idt_class_subjects`; Clubs and Government exceptions remain foreign-owned.
This includes `org_school_census_generation`, the `org_school_census_bump` and
`org_school_census_custody` functions, the `org_school_census_mutation` trigger on
`org_schools`, and the `org_school_census_custody` / `org_school_census_truncate`
triggers on the generation table. Their ownership is source-declared from
`2026_10_28_030000_create_org_school_census_generation.php`; it does not assert
installation or grant clients direct SQL access.

Таблицы (owns_tables карточки модуля): `edu_disciplines`, `idt_class_subjects`, `org_academic_years`, `org_buildings`, `org_calendar_days`, `org_class_groups`, `org_classes`, `org_rooms`, `org_school_census_generation`, `org_school_networks`, `org_school_types`, `org_schools`, `org_terms`.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `school.structure.read`
- `school.tenants.census`
- `school.tenants.read`
- `school.visibility.check`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `government.territories.read` (`government`): `SchoolOrg\Application\Ports\Government\TerritoryReader::activePair`
- `identity.global_grants.evaluate` (`identity`): `SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer::assertAllowed`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform tenancy/settings and Identity authority.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

### Local command outcomes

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

## Entry points

**Публичные порты.** `modules/school/SchoolOrg/src/Contracts/`; key readers include `SchoolReader`,
`SchoolClassReader`, `ScheduleSource`, `ClassTeachingReader` and `TerritoryReader`.
The owner HTTP query `school.tenants.census` pages the school directory with a
generation-bound proof. A census proof does not authorize lifecycle effects.

**Точки входа.** `modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php`, school onboarding,
calendar/schedule sources and organization readers.

## Tests

Run `TEST_RUN_ID=<id> make test-module MODULE=SchoolOrg`.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
