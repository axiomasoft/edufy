# Marketplace — паспорт модуля

**Registry:** `Marketplace` · `marketplace` · `Marketplace\` · `modules/commerce/Marketplace/src/`

**Registry dependencies:** `Platform`, `Identity`, `Tutoring`, `Billing`, `Moderation`, `Contingent`, `Files`

## Purpose

Adult author profiles, listings, moderation submissions, purchases, live sessions
and author settlement ledger.

## Ubiquitous language

- Listing publication is a moderated lifecycle.
- Author ledger is append-only settlement evidence.

## Owner

`commerce` — commerce

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Author/buyer eligibility and premoderation precede commercial effects.
- Money records are append-only.
- School scope is not silently applied to the B2C marketplace perimeter.

## Owned data

Owns `mkt_*` tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

—

нет данных на 2026-10-28

## Published events

- `marketplace.author.suspended`
- `marketplace.author.verified`
- `marketplace.listing.published`
- `marketplace.moderation.requested`

## Consumed contracts

- `identity.consent.read` (`identity`): `Marketplace\Application\Ports\Identity\ConsentService::currentScoped`
- `identity.erasure_tombstones.ensure_erasure_tombstone` (`identity`): `Marketplace\Application\Ports\Identity\ErasureTombstones::ensureErasureTombstone`
- `identity.global_grants.evaluate` (`identity`): `Marketplace\Application\Ports\Identity\PlatformModerationReader::canReviewClubVetting`
- `identity.global_grants.holders` (`identity`): `Marketplace\Application\Ports\Identity\PlatformModerationReader::actorIdsForClubVetting`
- `identity.guardianship.read` (`identity`): `Marketplace\Application\Ports\Identity\ParentRelationshipReader::linksParentToStudent`
- `identity.principal.resolve` (`identity`): `Marketplace\Application\Ports\Identity\AccountReader::exists`
- `identity.principal.resolve` (`identity`): `Marketplace\Application\Ports\Identity\AccountReader::isPlatformAdministrator`
- `identity.principal.resolve` (`identity`): `Marketplace\Application\Ports\Identity\CanonicalAccountResolver::effectiveId`
- `identity.principal.resolve` (`identity`): `Marketplace\Application\Ports\Identity\StudentAgeReader::ageYears`
- `identity.principal.resolve` (`identity`): `Marketplace\Application\Ports\Identity\StudentAgeReader::isMinor`
- `moderation.case_status.read` (`moderation`): `Marketplace\Application\Ports\Moderation\ListingReportStatus::hasConfirmedViolation`
- `moderation.case_status.read` (`moderation`): `Marketplace\Application\Ports\Moderation\ListingReportStatus::hasOpenReport`
- `moderation.prescreen.request` (`moderation`): `Marketplace\Application\Ports\Moderation\PrescreenPort::start`
- `moderation.sanctions.check` (`moderation`): `Marketplace\Application\Ports\Moderation\TeachingSanctionLookup::hasBlockingSanction`
- `platform.settings.snapshot_v2` (`platform`): `Marketplace\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses registry-declared Contracts for identity, billing, moderation, contingent and files.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/commerce/Marketplace/src/Contracts/`; key ports: `MarketplaceSettlement`,
`AuthorStanding`, `LiveConferenceProvider` and `LiveRecordingBoundary`.

**Точки входа.** `modules/commerce/Marketplace/src/MarketplaceServiceProvider.php`, listing/purchase/live-session
application services and moderation adapters.

## Tests

Run `tools/bin/suite commerce Marketplace <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Marketplace --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

The biometric architecture boundary (`LiveRecordingBoundary`) is explicitly Marketplace-owned.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
