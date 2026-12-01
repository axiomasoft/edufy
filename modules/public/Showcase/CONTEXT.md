# Showcase — паспорт модуля

**Registry:** `Showcase` · `showcase` · `Showcase\` · `modules/public/Showcase/src/`

**Registry dependencies:** `Platform`, `Identity`, `SchoolOrg`, `Social`, `Contingent`, `Files`

## Purpose

Public school pages/news and enrollment lead/funnel surfaces.

## Ubiquitous language

- Public news is a Showcase-owned projection from an explicitly promoted Social item.

## Owner

`public` — public-showcase

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Only explicitly promoted and permitted content becomes public.
- Public requests do not bypass enrollment authorization.

## Owned data

Owns `pub_*` tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

—

нет данных на 2026-10-28

## Published events

- `showcase.enrollment.activated`
- `showcase.enrollment_request.created`
- `showcase.enrollment_request.decided`

## Consumed contracts

- `community.public_posts.read` (`community`): `Showcase\Application\Ports\Community\NewsFeed::newsPostRefs`
- `community.public_posts.read` (`community`): `Showcase\Application\Ports\Community\SocialPort::hydrate`
- `community.public_posts.read` (`community`): `Showcase\Application\Ports\Community\SocialPort::publicPostRefs`
- `identity.guardianship.read` (`identity`): `Showcase\Application\Ports\Identity\ParentRelationshipReader::childrenAmong`
- `school.actor_context.resolve` (`school`): `Showcase\Application\Ports\School\SchoolMembershipReader::inSchool`
- `school.enrollment.activate` (`school`): `Showcase\Application\Ports\School\EnrollmentService::activate`
<!-- /generated:contracts -->

**Зависимости.** Uses registry-declared Contracts for school, promotion, contingent and files.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/public/Showcase/src/Contracts/`; `ShowcaseWriter` and `EnrollmentFunnelReader`.

**Точки входа.** `modules/public/Showcase/src/ShowcaseServiceProvider.php`, public writers/readers and enrollment FSM.

## Tests

Run `tools/bin/suite public Showcase <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Showcase --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28

### P03 public school card projection

`PublicSchoolCardShowcaseService` (`I25`) projects reference-only `schoolorg.public_card.*` events,
enforces monotonic tombstones and same-revision conflict quarantine, performs fresh owner reads on
anonymous renders via `PublicSchoolCardOwnerPort` (`UnavailablePublicSchoolCardOwnerPort` by default),
and supports bounded snapshot/changes rebuilds with generation switching.
