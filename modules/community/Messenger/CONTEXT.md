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

- `community.realtime.publish_alert`

## Public queries

- `community.realtime.authorize_channel`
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
- `school.audience.resolve` (`school`): `Messenger\Application\Ports\School\ClassStudentReader::studentIds`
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

HttpPrescreenGate omits an expected policy version: Moderation selects its current
policy and returns the authoritative active/current verdict. A new immutable
Messenger proposal is revision 1; a different supplied revision is refused rather
than treated as an edit. Malformed/noncurrent/revoked verdicts and owner outages
remain unavailable. Adapter HTTP and native send/release refuse caller SQL
transactions. Held release checks the exact stored prescreen ID before SQL and
carries that observed ID into the locked native release command. Existing immutable
source fingerprints retain body/attachment binding and reject changed retries.

CurrentPrescreenVerdictTest covers actual owner request/replay/status, noncurrent
policy/supersession/revoke, lost replies and native send/held release. The provider
unconfigured alert retains the request contract's school_messenger surface.
Conversation policy, capability opt-ins, Files grants and trusted human-completion
mutations are explicit test fixtures.
This qualifies neither a revised-proposal producer nor withdrawal of an already
published message; cross-service revocation can race the local commit. Production
activation and general Platform/appeal moderation authority remain separate.

## Entry points

**Публичные порты.** `modules/community/Messenger/src/Contracts/`; `MessengerPort`, channel/message references
and gate decision types.

**Точки входа.** `modules/community/Messenger/src/MessengerServiceProvider.php`, messenger facade,
holding queue and bridge inbox handlers.

## Tests

Run `tools/bin/suite community Messenger <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Messenger --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Production rejects fake driver selection and direct fake operations before any state or counter mutation (`production_fake_forbidden`).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28

N1.6 principal consumer (2026-11-04): explicit MessengerChatomServiceProvider composition
is qualified through real Community HTTP/request guard and Identity HTTP under separate
runtime LOGINs on guarded PostgreSQL16.11 new cases/167 successful assertions cover current
owner revisions/revoke/expiry, audience, forged headers, service authentication/grants,
SQL refusal and outage; actor API1/8 also passes. The existing manifest pin a55111c... was
restored in the clean private checkout without lock/repin/upstream changes. Default Chatom
routes remain disabled. Identity proof supplies no School grant; current School/consent/object
policy and student relay/message custody remain the next required host qualification.

N1.6 current ClassChannel audience (2026-11-04): HostAccess checks active School class and
current enrollment/teaching/homeroom or existing admin/director authority on channel/viewer
and target admission. Parent observers need a current Identity parent link to a student in
that class's complete current roster. ClassStudentReader reuses school.audience.resolve
with no historical rows/cache, complete=true and <=200 IDs. Pending School facts fail closed
on all core readers. Actual separate owner HTTP/PG16 host9 cases/68 successful assertions,
new unit8/23 and affected live2/15 PASS; exact receipts/RED are in N1.6 validation map.
Local component capability approvals, MessagePolicy rows, retained metadata and owner state
mutations are explicit fixtures; production activation/native storage are not qualified.
Identity guardianship legacy consent_given semantics are unchanged; personal transcript
personal-data consent/disclosure remains a distinct AiCore→Identity owner responsibility.

N1.6 personal-data consent owner/client and native private authority are qualified. The owning
Community TranscriptAuthorityHostTest runs normal native migrations, creates actual channel/
member/metadata/events through ChatomMessengerDriver and reads installed Ai authority through
real Identity/School/Community HTTP.2/62 PASS s0728181130549 includes the next BindTranscript
writer: persistence/repeat bind, real alternate assistant conflict, current revoke/retained
binding/regrant, all4 purposes, native revision and exact refs. Authorization refs bind purpose
and native channel revision while policy_revision stays policy identity; RED1/23 retained.
Earlier42P01 was only a contour without native migrations. One-human pre-assistant bind does
not require TranscriptMemberAccess, whose assistant/runtime integration remains unaccepted.
Three local metadata/event approvals and family/enrollment/config remain explicit fixtures;
no mock positive authority, native message/Turn/model/browser or production acceptance. Default
routes/admission remain disabled. Synchronous Community→Ai→Community callback is not the future
ADR-007 ingress; async source/current authority/runtime custody awaits managed N1.3/package N1.5.
Exact raw receipts, input hashes and all fixture diagnostics are in N1.6 validation map/ledger.
