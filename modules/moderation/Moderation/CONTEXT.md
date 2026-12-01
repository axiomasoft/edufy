# Moderation — паспорт модуля

**Registry:** `Moderation` · `moderation` · `Moderation\` · `modules/moderation/Moderation/src/`

**Registry dependencies:** `Platform`, `Identity`, `AiCore`, `Files`, `Contingent`, `Billing`

## Purpose

Shared prescreen, held-content queue, reports, sanctions, appeals and crisis signal flow.

## Ubiquitous language

- Held content is persisted but not published until a moderation resolution.
- Prescreen is the mandatory policy stage before a protected surface persists content.

## Owner

`moderation` — trust-safety

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Prescreen runs before persistence/publication.
- Sanctions and appeals follow the named FSM; no automatic escalation invents authority.
- Crisis reporting remains available when generative processing fails.

## Owned data

Owns `mod_*` tables, including `mod_sanction_source`, `mod_sanction_changes`
and `mod_sanction_snapshots` for the owner sanction projection ledger.

Таблицы (owns_tables карточки модуля): `mod_held_review_admissions`, `mod_held_review_decisions`, `mod_sanction_changes`, `mod_sanction_snapshots`, `mod_sanction_source`.

<!-- generated:contracts -->
## Public commands

- `moderation.held_message_reports.open`
- `moderation.held_prescreen_queue.enqueue`
- `moderation.prescreen.request`
- `moderation.queue.resolve`
- `moderation.reports.submit`
- `moderation.verdicts.revoke`

## Public queries

- `moderation.case_status.read`
- `moderation.prescreen.status`
- `moderation.prescreen_gate.resolve_held`
- `moderation.queue.list`
- `moderation.sanctions.check`

## Published events

- `moderation.appeal.resolved`
- `moderation.complaint.reported`
- `moderation.crisis.fork_failed`
- `moderation.crisis.manual_required`
- `moderation.provider.unconfigured`
- `moderation.sanction.expired`
- `moderation.sanction.issued`
- `moderation.sanction.revoked`
- `moderation.verdict.revoked`

## Consumed contracts

- `ai.crisis_detection_parser.parse` (`ai`): `Moderation\Application\Ports\Ai\CrisisDetectionParser::parse`
- `ai.crisis_reporter.report` (`ai`): `Moderation\Application\Ports\Ai\CrisisReporter::report`
- `ai.runs.read` (`ai`): `Moderation\Application\Ports\Ai\AgentTaskReader::isAttested`
- `ai.runs.read` (`ai`): `Moderation\Application\Ports\Ai\AgentTaskReader::isAwaitingConfirmation`
- `ai.runs.read` (`ai`): `Moderation\Application\Ports\Ai\AgentTaskReader::isCancellable`
- `ai.runs.read` (`ai`): `Moderation\Application\Ports\Ai\AgentTaskReader::output`
- `ai.runs.read` (`ai`): `Moderation\Application\Ports\Ai\AgentTaskReader::status`
- `ai.runs.request` (`ai`): `Moderation\Application\Ports\Ai\AgentRunner::run`
- `commerce.entitlement_port.credit_grant` (`commerce`): `Moderation\Application\Ports\Commerce\EntitlementPort::creditGrant`
- `commerce.entitlements.check` (`commerce`): `Moderation\Application\Ports\Commerce\EntitlementPort::isAgentEnabled`
- `identity.global_grants.evaluate` (`identity`): `Moderation\Application\Ports\Identity\PlatformModerationReader::canReviewClubVetting`
- `identity.global_grants.evaluate` (`identity`): `Moderation\Application\Ports\Identity\PrivacyReviewAuthority::authorize`
- `platform.audit_read_feed.for_action` (`platform`): `Moderation\Application\Ports\Platform\AuditReadFeed::forAction`
- `platform.settings.snapshot_v2` (`platform`): `Moderation\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.actor_context.resolve` (`school`): `Moderation\Application\Ports\School\SchoolPermissionReader::roleFor`
- `school.actor_context.resolve` (`school`): `Moderation\Application\Ports\School\SchoolStaffDirectory::isStaff`
- `school.audience.resolve` (`school`): `Moderation\Application\Ports\School\SchoolPermissionReader::actorIdsFor`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Contracts only and owns the ModKit package adapter.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

School permission and staff HTTP readers refuse every ambient SQL transaction,
including nested transactions, before network IO (`owner_io_requires_no_transaction`).
ComplaintProcess and SanctionProcess now prepare current owner facts outside SQL on
every invocation. SchoolSanctionAdmission holds those facts only for that exact
tenant, actor, target, operation and payload, then checks the local report/sanction
binding, status and revision under lock. A complaint resolution can delegate only
its planned nested issue, without another owner request. Finally clears the facts
on success or failure; no payload proof or shared permission cache is accepted.
Unexpected caller transactions, missing preparations and changed local bindings
fail closed. Direct FSM use with the real HTTP readers remains unavailable.

These are point-in-time owner observations, not a distributed atomic revoke
guarantee. Revocation after the last owner response can race the local commit;
there is no invented observation TTL or permanent authority. School facts do not
grant Platform authority. The existing Platform club-vetting reader is observed
separately without its generic request cache; this does not settle the independent
general human-moderator policy. Appeal authority/issuer independence are unchanged;
the actual outside-SQL appeal preparation path is not qualified here.
SchoolAuthorityIoBoundaryTest covers actual School HTTP current facts, positive
complaint/issue/revoke, binding changes, nested transactions and rollback/replay.
SanctionOwnerDeliveryTest adds real School reviewer preflight through owner outbox,
consumer delivery, demotion denial and provenance-owned membership restoration.
Seeded memberships/service credentials and trusted actor IDs remain test fixtures;
these checks do not qualify a production end-user principal or activate delivery.

## Entry points

**Публичные порты.** `modules/moderation/Moderation/src/Contracts/`; key ports: `PrescreenGate`,
`ModerationQueue`, `ActiveComplaintReader` and school analytics readers.

**Точки входа.** `modules/moderation/Moderation/src/ModerationServiceProvider.php`, prescreen adapters,
complaint/sanction application services and queue handlers.

## Tests

Run `tools/bin/suite moderation Moderation <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Moderation --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `CurrentPrescreenVerdictTest`, `SanctionMembershipEffectTest`, `HeldReviewHumanDecisionTest` (`mod_held_review_admissions` / `mod_held_review_decisions` gates M0–M7), and `ManualCrisisContourTest` (`mod_manual_crisis_signals` + `moderation.crisis.manual_required`).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
