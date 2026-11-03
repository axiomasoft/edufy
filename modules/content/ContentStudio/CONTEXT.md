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

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/content/ContentStudio/src/Contracts/`; key ports: `KbResolverPort`,
`LegalPublicationGate`, provider descriptors/adapters and `PretrainingGate`.

**Точки входа.** `modules/content/ContentStudio/src/ContentStudioServiceProvider.php`, knowledge resolvers,
generation pipelines and publication jobs.

## Tests

Run `php tools/bin/test content [filter]` from the host; the wrapper synchronizes
path packages and uses a run-owned disposable database.

`LibrarySegmentSelectionTest` verifies the existing owner query on published input
rows, with deterministic module sequence. Publication, entitlement and provider
acceptance remain separate, open obligations.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
