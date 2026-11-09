# Social — паспорт модуля

**Registry:** `Social` · `social` · `Social\` · `modules/community/Social/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Contingent`, `Moderation`, `AiCore`

## Purpose

School social surfaces, contour resolution, audience floors, post metadata, polls
and controlled promotion to public showcase surfaces.

## Ubiquitous language

- Social contour combines actor, school and surface policy.
- Promotion is a governed copy/publication transition, not implicit visibility widening.

## Owner

`community` — community

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Audience/age floors are evaluated before publication.
- Promotion never bypasses moderation or inherited hide state.
- School/member contour is explicit.

## Owned data

Owns `soc_post_promotions` (human-confirmed promotion staging), `soc_post_meta`, `soc_polls`, `soc_poll_votes` and `soc_class_surfaces`.

Таблицы (owns_tables карточки модуля): `soc_class_surfaces`, `soc_consent_review_resolutions`, `soc_poll_votes`, `soc_polls`, `soc_post_meta`, `soc_post_promotions`.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `community.public_posts.read`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `identity.consent.read` (`identity`): `Social\Application\Ports\Identity\ConsentHistory::revocations`
- `identity.consent.read` (`identity`): `Social\Application\Ports\Identity\ConsentService::current`
- `identity.global_grants.evaluate` (`identity`): `Social\Application\Ports\Identity\PrivacyReviewAuthority::authorize`
- `identity.guardianship.read` (`identity`): `Social\Application\Ports\Identity\ParentRelationshipReader::parentsForStudents`
- `identity.principal.resolve` (`identity`): `Social\Application\Ports\Identity\AccountFacts::exists`
- `identity.principal.resolve` (`identity`): `Social\Application\Ports\Identity\StudentAgeReader::ageBand`
- `platform.lifecycle_school_directory.read` (`platform`): `Social\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.settings.snapshot_v2` (`platform`): `Social\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.actor_context.resolve` (`school`): `Social\Application\Ports\School\SchoolMembershipReader::inSchool`
- `school.audience.resolve` (`school`): `Social\Application\Ports\School\SchoolAudience::classStudentIds`
- `school.audience.resolve` (`school`): `Social\Application\Ports\School\SchoolAudience::classTeacherUserIds`
- `school.audience.resolve` (`school`): `Social\Application\Ports\School\SchoolAudience::schoolStaffUserIds`
- `school.audience.resolve` (`school`): `Social\Application\Ports\School\SchoolAudience::schoolStudentIds`
- `school.enrollment.verify` (`school`): `Social\Application\Ports\School\SchoolAudience::isStudentEnrolled`
- `school.structure.read` (`school`): `Social\Application\Ports\School\SchoolAudience::classArchiveFacts`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Contracts and owns the SocKit adapter.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/community/Social/src/Contracts/`; `SocialPort`, `SocialScope`, `SocialSurface`
and typed post/group references.

**Точки входа.** `modules/community/Social/src/SocialServiceProvider.php`, social facade adapters and promotion handlers.

## Tests

Run `tools/bin/suite community Social <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Social --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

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
