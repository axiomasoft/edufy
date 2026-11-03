# Messenger — паспорт модуля

**Registry:** `Messenger` · `messenger` · `Messenger\` · `modules/community/Messenger/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Moderation`, `Social`, `Clubs`

## Purpose

School messaging policy, channels, holding queue and Social-event bridge over Chatom.

## Ubiquitous language

- Messenger gate is the host policy check performed before Chatom operations.
- Held message awaits moderation resolution and is not visible as delivered content.

## Owner

`community` — community

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Policy and prescreen run before message persistence/publication.
- Bridge replay is idempotent.
- Package routes remain closed outside the owning facade.

## Owned data

Owns `msg_*` policy/meta/holding/bridge tables declared by the module map.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `community.visibility.check`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `ai.artifacts.visibility` (`ai`): `Messenger\Application\Ports\Ai\ArtifactReferenceVisibility::visible`
- `ai.chat_transcript.authority` (`ai`): `Messenger\Application\Ports\Ai\TranscriptAuthority::current`
- `content.visibility.check` (`content`): `Messenger\Application\Ports\Content\ContentReferenceVisibility::read`
- `identity.guardianship.read` (`identity`): `Messenger\Application\Ports\Identity\ParentRelationshipReader::childrenAmong`
- `identity.guardianship.read` (`identity`): `Messenger\Application\Ports\Identity\ParentRelationshipReader::parentsForStudents`
- `identity.principal.resolve` (`identity`): `Messenger\Application\Ports\Identity\AccountFacts::ageYears`
- `identity.principal.resolve` (`identity`): `Messenger\Application\Ports\Identity\StudentAgeReader::ageBand`
- `moderation.case_status.read` (`moderation`): `Messenger\Application\Ports\Moderation\ActiveComplaintReader::isActive`
- `moderation.held_message_reports.open` (`moderation`): `Messenger\Application\Ports\Moderation\HeldMessageReports::open`
- `moderation.prescreen.request` (`moderation`): `Messenger\Application\Ports\Moderation\PrescreenGate::screen`
- `moderation.prescreen_gate.resolve_held` (`moderation`): `Messenger\Application\Ports\Moderation\PrescreenGate::resolveHeld`
- `platform.lifecycle_school_directory.read` (`platform`): `Messenger\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.settings.snapshot_v2` (`platform`): `Messenger\Application\Ports\Platform\SettingsPort::resolveMany`
- `platform.transcript_cleanup.authorize` (`platform`): `Messenger\Application\Ports\Platform\TranscriptCleanupGrantReader::current`
- `school.actor_context.resolve` (`school`): `Messenger\Application\Ports\School\ClassTeachingReader::teaches`
- `school.actor_context.resolve` (`school`): `Messenger\Application\Ports\School\SchoolMembershipReader::inSchool`
- `school.club_membership.read` (`school`): `Messenger\Application\Ports\School\ClubLeadership::canLead`
- `school.club_membership.read` (`school`): `Messenger\Application\Ports\School\ClubMembershipReader::belongsToSchool`
- `school.club_membership.read` (`school`): `Messenger\Application\Ports\School\ClubMembershipReader::isActiveMember`
- `school.enrollment.verify` (`school`): `Messenger\Application\Ports\School\JournalStudentReader::enrolled`
- `school.structure.read` (`school`): `Messenger\Application\Ports\School\SchoolClassReader::get`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Contracts and owns the Chatom adapter.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/community/Messenger/src/Contracts/`; `MessengerPort`, channel/message references
and gate decision types.

**Точки входа.** `modules/community/Messenger/src/MessengerServiceProvider.php`, messenger facade,
holding queue and bridge inbox handlers.

## Tests

Run `TEST_RUN_ID=<id> make test-module MODULE=Messenger`.


Production rejects fake driver selection and every direct fake operation before
any state, reference or counter mutation (`production_fake_forbidden`). Testing
fixtures remain available. The external-delivery obligation remains open;
this refusal does not certify delivery.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
