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

Таблицы (owns_tables карточки модуля): `mod_sanction_changes`, `mod_sanction_snapshots`, `mod_sanction_source`.

<!-- generated:contracts -->
## Public commands

- `moderation.held_message_reports.open`
- `moderation.held_prescreen_queue.enqueue`
- `moderation.prescreen.request`
- `moderation.reports.submit`
- `moderation.verdicts.revoke`

## Public queries

- `moderation.case_status.read`
- `moderation.prescreen.status`
- `moderation.prescreen_gate.resolve_held`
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

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/moderation/Moderation/src/Contracts/`; key ports: `PrescreenGate`,
`ModerationQueue`, `ActiveComplaintReader` and school analytics readers.

**Точки входа.** `modules/moderation/Moderation/src/ModerationServiceProvider.php`, prescreen adapters,
complaint/sanction application services and queue handlers.

## Tests

Run `TEST_RUN_ID=<id> make test-module MODULE=Moderation`.


The six bound wire commands use the owner-local PostgreSQL registry. Current actor/moderator authority is resolved before admission and every replay; immutable request-keyed facts carry it into the short local commit. Exact caller/operation/body admission precedes external preparation. Local effects, audit, outbox and wire outcome commit together; terminal rejection first rolls back partial local effects. Outcomes retain at least seven days and are not automatically deleted while custody may be unresolved. Service-only commands do not infer end-user authority.

Prescreen keeps its existing durable started/prepared/committed phases. Commerce and AI run outside SQL locks; the final commit locks and rechecks the object and current verdict, including replay. A lost started AgentRunner attempt remains unavailable without redispatch; prepared results retry only the local commit. The wire protocol still lacks student context for the crisis branch and retains its existing failure event. Default unavailable-provider behavior remains a human hold.

Wire danger-report submission prepares its existing optional AI handoff outside SQL using a retained source-key/report identity. A started unknown handoff is never redispatched; reporting still commits the human signal and fallback audit. Standalone report callers retain their existing API. Neither the service bearer nor these durability mechanisms introduce new user authority or a remote reconciliation protocol. Runtime tests name moderator, Commerce and AI fixtures explicitly; they do not prove production provider availability.

School-bound manual danger/moderator crisis escalation atomically retains one `mod_manual_crisis_signals` row and `moderation.crisis.manual_required` outbox fact per report. It requires no student subject or optional AI/Commerce. Failure to retain the required signal rolls back the complaint transaction. Notifications resolves the current school admin/director audience; unscoped platform reports keep their existing human queue. The signal contains only report ID and trigger source; its used custody refuses destructive downgrade. Actual four-owner runtime delivery and replay are covered by ManualCrisisContourTest; complaint actor admission is a separate component boundary.

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
