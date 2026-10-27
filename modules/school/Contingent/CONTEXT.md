# Contingent — паспорт модуля

**Registry:** `Contingent` · `contingent` · `Contingent\` · `modules/school/Contingent/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Files`

## Назначение

School/staff/student memberships, enrollments, transfers, leaves, promotion,
expulsion, class movement and staff verification.

## Термины

- School enrollment and class enrollment are separate grains.
- Transfer is an explicit state transition with one owning write path.

## Данные

Owns the registry-listed `idt_*` contingent tables and `org_class_transfers`.
This includes `idt_staff_sanctions`, `idt_sanction_projection_source`,
`idt_sanction_projection_runs`, `idt_sanction_projection_records` and
`idt_reporting_source_observations`. Moderation retains ownership of its source
sanctions; these Contingent tables hold local observations and projections.

## Публичные порты

`modules/school/Contingent/src/Contracts/`; key ports: `EnrollmentService`,
`TransferProcess`, `TransferNotifier`, transition processes and school/student readers.

## Зависимости

Uses Platform, Identity, SchoolOrg and Files Contracts. Notifications implements the
exact `TransferNotifier` reverse port without a general reverse module edge.

## Инварианты

- At most one active school episode per student and compatible active class enrollment.
- Transition effects are tenant-scoped and transactional.
- Upstream consumers receive versioned events/ports, not table access.

## Точки входа

`modules/school/Contingent/src/ContingentServiceProvider.php`, enrollment/transition
application services, detectors and event publication.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Contingent`. For contract impact use
`INCLUDE_CONSUMERS=1`; it includes the documented Notifications transfer contract once.

## Crisis fact boundary

The existing native recipient reader is `Contracts/CrisisStakeholderReader`.
`school.crisis_stakeholder_reader.recipient_user_ids` confines its subject to
current enrollment in the explicit school before resolving parents or staff.
It returns opaque IDs only. Legal relationships use the existing Identity
parent client; an unanswered lookup stays unavailable. No peer availability
flag substitutes for that read, and optional AI is not a dependency.

## Autonomous membership command durability

The four bound platform-ban membership commands accept the authenticated
Moderation service and their existing platform/per-school scope. They do not
resolve an end-user principal or accept payload authority flags. Credentials and
operation allowlists are checked before every replay; the local callback checks
the service/scope again under the command lock. Each writer runs in a savepoint
inside the SchoolOrg outcome transaction, including terminal-error rollback.
No foreign-owner IO is part of these writers; ambient commands are refused.

The existing restore-all writer retains its platform tenant predicate, so it
does not restore school rows. Command durability retains that behavior, including its outcome;
a change to restoration policy is outside this durability repair. Per-school
restoration, activation flags, fired dates and unrelated users remain unchanged.
No new membership audit/outbox event or unbound enrollment endpoint is introduced.
Run `php tools/bin/test school SchoolCommandRuntimeTest`.
