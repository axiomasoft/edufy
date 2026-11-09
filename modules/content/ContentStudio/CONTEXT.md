# ContentStudio — паспорт модуля

**Registry:** `ContentStudio` · `studio` · `ContentStudio\` · `modules/content/ContentStudio/src/`

**Registry dependencies:** `Platform`, `Library`, `AiCore`, `Files`, `Identity`, `Billing`, `Contingent`

## Purpose

Inherited knowledge base and governed batch production of learning/video content.

## Ubiquitous language

- Knowledge resolution applies inheritance and publication gates to source entries.
- Production manifest records provider, legal, age and credit decisions for an output.

## Owner

`content` — content-learning

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Legal, age, moderation and entitlement gates precede publication.
- Provider residency/capability is recorded in the production manifest.
- Knowledge overrides preserve tenant and inheritance boundaries.

## Owned data

Owns `kb_*`, `cnt_*` and `vid_*` tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

- `content.passages.read`
- `content.visibility.check`

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

- `ai.agents.read` (`ai`): `ContentStudio\Application\Ports\Ai\ProductionProvenance::agentCreditPrice`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\AgentTaskReader::isAttested`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\AgentTaskReader::isAwaitingConfirmation`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\AgentTaskReader::isCancellable`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\AgentTaskReader::output`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\AgentTaskReader::status`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\ProductionProvenance::promptHashes`
- `ai.runs.read` (`ai`): `ContentStudio\Application\Ports\Ai\ProductionProvenance::taskSummaries`
- `ai.runs.request` (`ai`): `ContentStudio\Application\Ports\Ai\AgentRunner::run`
- `commerce.entitlement_port.credit_grant` (`commerce`): `ContentStudio\Application\Ports\Commerce\EntitlementPort::creditGrant`
- `commerce.entitlements.check` (`commerce`): `ContentStudio\Application\Ports\Commerce\EntitlementPort::isAgentEnabled`
- `commerce.reservations.release` (`commerce`): `ContentStudio\Application\Ports\Commerce\CreditReservationRelease::release`
- `commerce.reservations.reserve` (`commerce`): `ContentStudio\Application\Ports\Commerce\CreditReservations::reserve`
- `identity.anonymized_actors.first_or_create_by_email` (`identity`): `ContentStudio\Application\Ports\Identity\AnonymizedActors::firstOrCreateByEmail`
- `moderation.held_prescreen_queue.enqueue` (`moderation`): `ContentStudio\Application\Ports\Moderation\HeldPrescreenQueue::enqueue`
- `platform.scope_level_registry.active_levels_for` (`platform`): `ContentStudio\Application\Ports\Platform\ScopeLevelRegistry::activeLevelsFor`
- `platform.settings.snapshot_v2` (`platform`): `ContentStudio\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.structure.read` (`school`): `ContentStudio\Application\Ports\School\ClassDirectory::schoolIdOfClass`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Contracts; ContentStudio supplies AiCore's consumer-owned topic-resolution port.

## Authorization

`content.passages.read` accepts only authenticated AiCore calls for the current student.
The real HTTP host chain is covered by AiCore's `KbPassageHostTest`: Content uses actual
Identity/School/Platform responses under separate runtime LOGINs. Withdrawal reads local
accepted custody directly and does not construct the outbound publication coordinator.
Identity supplies the audience-`ai` principal and age; School supplies current enrollment
and active class/school; Platform supplies KB scope levels. The repeated audience observation
must agree before an owner-local read-only snapshot selects the effective entry. Publication
basis, material revision, durable withdrawal and current source legal clearance are required.
Only a nonblank version-1 `student_safe` section of at most 4096 UTF-8 bytes is returned,
with original locator and provenance. Teacher-only/unknown sections and unavailable facts
never supply text. The route defaults off; configuration is documented in `contracts/README.md`.

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/content/ContentStudio/src/Contracts/`; key ports: `KbResolverPort`,
`LegalPublicationGate`, provider descriptors/adapters and `PretrainingGate`.

**Точки входа.** `modules/content/ContentStudio/src/ContentStudioServiceProvider.php`, knowledge resolvers,
generation pipelines and publication jobs.

## Tests

Run `tools/bin/suite content ContentStudio <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module ContentStudio --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `LibrarySegmentSelectionTest` (published segment selection), `MaterialOriginalRightsRevisionTest` and `MaterialRightsExpiryTest` (`kb_material_originals` and `kb_material_rights_revisions` custody, effective/expiry window enforcement, fail-closed `VaulterMaterialOriginalCustody` and `AzguardMaterialRightsAuthority` adapters).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
