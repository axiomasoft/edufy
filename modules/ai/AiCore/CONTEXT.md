# AiCore — паспорт модуля

**Registry:** `AiCore` · `aicore` · `AiCore\` · `modules/ai/AiCore/src/`

**Registry dependencies:** `Platform`, `Identity`, `Billing`

## Purpose

AI agent/task lifecycle, tutoring sessions, voice seam, crisis signals, metering
and person-level knowledge aggregates.

## Ubiquitous language

- Agent task is a governed lifecycle with explicit confirmation and metering.
- Knowledge map is person-level derived learning state, not content ownership.
- Author-confirmed report is the author's accepted report from the dictation flow.
  Author confirmation does not grant school approval, ministry submission or disclosure
  to parents. The separate school-approved internal document is defined by
  [SchoolOrg](../../school/SchoolOrg/CONTEXT.md#ubiquitous-language).

## Owner

`ai` — ai

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- AI cannot directly write product-domain truth such as marks.
- Credit/entitlement checks precede billable publication.
- Crisis handling remains independent from generative output success.
- Registry resolution enforces each hard-floor agent definition after reading the
  local policy snapshot. Enum overrides cannot weaken HomeworkCheck or
  ReportDictation below confirmation; configurable autonomy still uses settings.

### Proposal boundary

`ConfirmAgentRun` confirms an AI proposal only: initiating actor, current personal-data consent for a named student and confirmed capture are required. `AgentTaskReader::isAttested` rechecks consent at the owner command read; it is not domain authorization. Journal `CurrentMarkWriter::recordAiConfirmed` and Content publication commands own product authorization and writes. AI never invokes them from task confirmation. `ConfirmDictation` accepts only local `tch_reports`; Journal/Social routes refuse before a transition or remote command. Owner wire acceptance and consent-event delivery are not certified here (Content owner commands, AI consumer delivery obligations and lifecycle integration).

Proposal rejection checks the initiating actor before its idempotent terminal
return. The initiator can discard a proposal after consent withdrawal. Lifecycle
tests explicitly commit admission before running the worker; owner-local
`carrier_audit` / `carrier_outbox` replace Platform ORM assertions. Committed
test cases select their own ServiceTestCase/CommittedRunDatabase binding and
invalidate the migrated-state flag for the next case.

`StartDictation` checks its owner capability and the native session/student
relationship before opening a voice provider. The voice lifecycle tests drive
the queued draft through the worker after commit and exercise only AI-owned
report effects; Journal/Social routes remain owner-command boundaries.

Tutor offline fixtures ship in `resources/eval/tutor`; `ai:eval:tutor` uses that package-relative path and refuses empty discovery. Inv60 and SocraticGate exercise all three fixtures.

### Identity reads

`AI_IDENTITY_URL` and `AI_IDENTITY_CREDENTIAL` select consumer-owned consent, revocation-history and age-fact wire readers. Missing configuration, owner refusal/outage and a response for a different subject/purpose/school fail closed; an empty history is distinct from a failed read. Each protected decision uses a current owner read. AI has no consent mutation port after the relay removal. Membership schoolIds/inSchool now use the existing Identity facade, backed by School facts. AI validates opaque subjects and the explicit school before IO; no positive membership cache. Unused staff-directory methods were removed from the AI port. Privacy authority uses the current Identity granting-role query; denied authority and unavailable facts stay distinct. This fact does not authenticate an end user before an AI effect. Crisis recipient facts also use the current Identity facade backed by School. School confines the subject to its current enrollment; AI accepts only typed UUID lists. Missing or unanswered reads remain unavailable. Live owner delivery is separate acceptance.

N1.6 current personal-data consent (2026-11-05): the installed AiCore HTTP read binding
is qualified against real Identity grant/revoke/read commands and separate runtime LOGINs on
PostgreSQL16. The same live consumer observes append-only revoke/regrant; original grant bytes
remain unchanged. Exact school/student/type/grouping, caller credentials/grants, outage and
SQL-before-HTTP refusal are covered. IdentityConsents accepts exactly one requested current row
and validates UUID/policy/time evidence for current and revocation records; malformed or pending
replies never become disclosure authority.5 distinct owner/client cases129 successful assertions,
unit17/17 covered and affected consent/history15/27 PASS; all RED/fixture errors are retained in N1.6
validation map and the test ledger. Positive native private authority and subsequent BindTranscript are now qualified by the
owning Community scenario2/62 (s0728181130549): actual native migrations/writers and separate
Ai/Identity/School/Community HTTP/runtime LOGINs. TranscriptAuthority keeps policy_revision as
policy identity; authorization_ref binds that policy, purpose and native channel revision.
The actual purpose collision RED1/23 is retained. Native human-only private channel, grant/
revoke/regrant, archive/foreign refs, binding replay/assistant conflict and retained binding
are covered. Earlier42P01 was a non-native fixture limitation, not an external package blocker.
Exactly3 local metadata/event capability approvals and family/enrollment/config are explicit
fixtures. No assistant membership/message/Turn/runtime/browser or production qualification;
synchronous callback is not ADR-007 user-ingress acceptance. Next is async source/runtime
custody through the incoming managed capability, not repeating these completed slices.

`PersonalArtifactLock` is an AI-local Contract implemented by `SerializePersonalArtifacts`. Models use the Contract; the Application implementation owns the local transaction and subject lock. No PHP callback, common transaction or lock crosses into Identity. Current consent is rechecked for each protected operation; local artifact mutation/rollback stay atomic. This does not promise instantaneous cross-service revocation or atomic co-commit with Identity.

`identity.biometric_consent.revoked` replaces the old in-process ceiling relay (B2b2). Its AI consumer records a carrier intent with the inbox transaction; `ai:consents:apply` runs after commit and rechecks the current ceiling before degrading active sessions. Degradation works when the avatar adapter is down; delayed revocation never overrides a newer current grant. One automatic carrier attempt is allowed; failed/interrupted claims remain operator work and make the command fail. The scheduler invokes the command each minute. Live transport/membership wiring is separate acceptance; this is not evidence of running external services.

### Owner delivery disposition

`EntitlementPort::isAgentEnabled` reads the current Commerce decision through
`AI_COMMERCE_URL` / `AI_COMMERCE_CREDENTIAL`. Disabled and unanswered decisions
both block admission before a task or reservation; unanswered facts remain
unavailable. Local agent defaults do not grant Commerce entitlement. The unused
copied `creditGrant` method is retired from the AI port.

The 19 legacy lifecycle/retention and notification-category consumer methods
remain explicitly unavailable pending owner lifecycle integration under the owner decision of
2026-10-15. Their current ledger links are blocked, not delivered APIs.
The existing required local settings policy snapshot is separate and remains
its current mechanism. These dispositions confer no production or business PASS.

### Credit spend report

`CreditLedgerQuery::entriesFor` uses configured Commerce wire pages with one
frozen sequence frontier and a bounded read budget. Missing configuration and
an unanswered or inconsistent later page fail the complete report. Legacy
repair selectors are retired; this reader never repairs money.

`CreditSpendReport` consumes at most 500 entries per native task lookup batch;
page-local generator keys are normalized before chunking. It resolves legacy
AI task references and current reservation references only inside the explicit
school. Unmatched or differently typed references keep the existing unknown
bucket; ambiguous native reservation attribution refuses instead of guessing.
The operator command is `ai:credits:spend-report <accountId> --school=<UUID>`;
Commerce checks the current school/account binding on every page. A global
account report without a named school is unavailable through this boundary.

`ai:reconcile:credits <accountId> --school=<UUID>` now produces a read-only
legacy audit for an operator. It reads all Commerce pages before returning,
limits detailed findings to 1000 and reports full discrepancy counts. Native
intents/executions and reservation references are excluded from legacy orphan
classification, including capture-confirmed tasks pending local finalization.
The report is an observation across owners, not an atomic proof authorizing a
payment. It never consumes, adjusts, compensates or changes tasks. The global
daily repair schedule and its task-write exemption are removed. Automatic
money recovery remains `ai:runs:reconcile <schoolId>` through the existing
durable reserve/capture/release protocol. Old task-completion consume/release,
unused gate/scan adapters and their foreign SQL are retired; Commerce owner APIs
for other consumers remain. New tasks reject legacy credit-account admission.
Legacy terminal edges require operator review and retain the task/slot. Before
provider IO, a paid queued execution needs its matching reserved durable intent;
absent or inconsistent payment proof becomes retained operator-needed uncertainty.

`SweepStaleRunsJob` requires a named school and marks an actually stale running
execution `uncertain`; it never manufactures a task failure or releases money or
the active subject slot. It locks execution, task, then intent, rechecking both
timestamps and any settlement decision. Known results, uncertain/confirmed capture,
fresh execution claims and awaiting-confirmation tasks remain with durable recovery.
Legacy work without an execution is retained and reported for operator review.
The explicit-school `ai:tasks:sweep` branch needs no global school directory;
global enumeration remains the separately unavailable lifecycle boundary.
Automatic terminal task edges reject running/uncertain provider execution, while
a later known result can still be settled by the existing durable worker.

`CreditAccountXorViolationDetector` mirrors the native paying-context CHECK:
positive cost requires either a retained legacy account or an opaque durable
reservation. A reservation-backed run is not a missing-account violation. Its
query uses the current tenant; native tests inject an invalid row under reversible
transactional DDL and also prove valid reservation references. Duplicate checks
formerly loaded in Commerce now point to the executed AI test. This does not
certify the owner outcome of a reservation or enable a legacy money API.

`PublishedWithoutEntitlementDetector` audits only the current native school slice
and reads the current Commerce decision. Local agent defaults do not grant money
authority; unanswered owner facts fail the audit. Its unused local-grant fallback
is retired. These detector cases do not certify actual publication or delivery.

Paid `AgentTaskReader` output and attestation require confirmed capture plus a
current Commerce grant. Paid personal output also rechecks the same current
`personal_data` consent used by attestation. Withdrawal hides the private result;
regrant can reveal it without another capture. Unanswered facts fail closed.
The Commerce read refuses a local transaction before IO, so a caller must check
paid disclosure outside SQL locks. Stored private output and money history remain.

### Crisis enqueue and acknowledgment

`CrisisReporterImpl` atomically commits the native crisis, exact school/source
correlation and local outbox before optional generation. Enqueue never sets
`parent_notified_at`. The approved Notifications native parent inbox emits
`notifications.crisis.inbox_delivered`; AI consumes it as `ai.crisis_receipt`.
The fenced receiver validates the typed receipt and matches its saved
source/crisis/student/school before setting the receipt reference and timestamp
once, in the inbox/ACK transaction. SQL transport authenticates the owning sender;
a payload actor or recipient list grants no authority.

`parent_notified_at` records AI's observation of the confirmed receipt, a
conservative latency bound in AI's clock. The E1 payload retains Notifications'
actual inbox-recording time. Legacy raw timestamps without receipt references
are not confirmed delivery for SLA/detector queries. Backfill binds only one exact
explicitly scoped owning outbox fact; absent or ambiguous provenance stays
unbound. Used correlations refuse schema rollback rather than losing evidence.

Native receiver/migration tests execute under disposable resources, including
real ai_runtime reception and foreign producer refusal. Remote publications are
explicit transport fixtures; these components do not certify live
AI→Notifications→AI or Identity/School acceptance. CrisisContour/root acceptance
and closing full remain pending. Human read and external delivery are separate.

### Crisis data access

`ReadCrisisEvent` uses current `CrisisEventPolicy` for each event, fragment and
review-queue entry. Explicit school context must equal the requested school;
membership/stakeholder facts decide object access. The supplied actor role is an
audit label, never a permission. Only id/student/source metadata is read for
authorization; durable sensitive-read audit succeeds before loading the full
event or transcript. Missing owner facts fail closed. The authenticated entrypoint
remains responsible for actor identity, as with other local actions. Tests preserve
original root actor/basis/no-transcript audit and unrelated staff denial, with
explicit Identity doubles, revoke, context negatives and audit-failure order.
These are native AI component facts, not live owner acceptance.

### Native crisis acceptance

`CrisisContourTest` now drives actual separate Identity, School and Notifications
apps with their runtime LOGINs and guarded run storage. The AI sender publishes
its own outbox through Relay; Notifications resolves current parents/contacts
through real Identity -> School -> Identity HTTP adapters, commits every native
parent inbox and emits its own receipt, which the actual AI consumer applies.
No synthetic publication or direct listener certifies this contour. Contact
revocation retains uncertainty without an inbox/receipt; recovery and duplicates
preserve once-only delivery. The actual AI reader also uses live membership facts
for director access, spoofed-role denial and other-school denial, with durable
local read audit. Optional preferences, consent and failed generation do not
suppress this native floor. Target4/4/55assertions; gate g1143303540957 PASS,
AI352/352,Identity83/83,Notifications39/39,School suites17passed/1no-tests.
The earlier component-only limitations describe their historical test fixtures;
this proof is run-owned local acceptance, not production SLA, a real LLM sandbox
or the separately deferred Moderation-to-AI actor-principal protocol.


`ResolveSubjectScope` resolves AI-owned `ai_session` from the actual current-tenant
model, checks its school/student and optional external-session correlation, and
infers an omitted student only from that owning record. Run admission refuses a
mismatch before reservation/task creation. This owning object validation does not
supply initiating-actor custody or implement durable asynchronous session closure.

### Native run operation identity

An optional `AgentRunRequest.operationId` binds the immutable request body to one
AI task and execution, including after task completion. Paid intents retain that
same ID and body fingerprint before reserve. A changed body refuses; unknown
reserve and lost admission commit acknowledgment reuse the same work. Unkeyed
callers cannot adopt identified active tasks. SQL enforces paired, unique,
immutable task references and refuses rollback of used custody. Nullable legacy
callers retain their prior interface. This is orchestration, not actor permission,
and session close still needs its own durable actor/request/finalization state.
The schema design is in docs/ai/application/run-lifecycle.md.

### Profile authorization before local locks

`PersonalArtifactWriter` observes current consent/erasure facts outside SQL, then
runs one AI-local atomic mutation under `PersonalArtifactLock`. Nested writes use
only the active exact student/school operation; finally retires that decision,
including on rollback. It is neither actor authentication nor a persisted grant.
Unsupported/missing scope is not inferred as platform. Repository/model writes
share this boundary. `UpdateKnowledgeMap.prepare` resolves content correlation
outside SQL; `PreparedKnowledgeRun` is data only and pins its school context.
`applyPrepared` still authorizes a new operation, unless already inside the exact
active authorized callback. Caller transactions without preparation refuse before
owner IO. Current revoke and unavailable facts still fail closed; no co-commit
or instantaneous cross-service revocation is claimed. These are component facts,
not Platform-wide lifecycle acceptance. Task payload settlement checks remain a
separate no-IO-under-lock repair; async session closure is still in progress.

### Personal task settlement authorization

For personal lesson-summary/recommendation output, settlement reads current
consent/erasure before taking its local execution/task/intent locks. The payload
writer participates only in that exact active student/school operation; an
unprepared caller transaction refuses before owner IO. All settlement state is
rechecked under lock. Capture confirmation stays durable even when current
consent blocks local output; bounded local retries retain custody without
release or recapture. Backoff/operator rows do not request a fresh write grant.
The facts are current observations, not an atomic cross-service revocation
promise or Platform lifecycle acceptance. Native tests use explicit owner doubles.

## Owned data

Owns registry-listed `ai_*`, `tch_*` and `idt_knowledge_map` tables, including
`ai_wire_commands` and `ai_run_request_admissions` for durable command and run
admission custody.

Таблицы (owns_tables карточки модуля): `ai_agents`, `ai_crisis_events`, `ai_cross_border_notifications`, `ai_cross_border_recipients`, `ai_lesson_summaries`, `ai_primary_collections`, `ai_privacy_review_resolutions`, `ai_recommendations`, `ai_run_executions`, `ai_run_intents`, `ai_run_request_admissions`, `ai_sessions`, `ai_task_payloads`, `ai_task_slots`, `ai_tasks`, `ai_vlm_results`, `ai_wire_commands`, `idt_knowledge_map`.

<!-- generated:contracts -->
## Public commands

- `ai.controllm.rate_cards.upsert`
- `ai.controllm.reconciliations.resolve`
- `ai.runs.decide`
- `ai.runs.request`

## Public queries

- `ai.agents.read`
- `ai.artifacts.visibility`
- `ai.chat_transcript.authority`
- `ai.crisis_detection_parser.parse`
- `ai.runs.events.read`
- `ai.runs.read`

## Published events

- `aicore.credit.bijection_repair`
- `aicore.crisis.detected`
- `aicore.run.completed`

## Consumed contracts

- `commerce.entitlements.check` (`commerce`): `AiCore\Application\Ports\Commerce\EntitlementPort::isAgentEnabled`
- `commerce.ledger.read` (`commerce`): `AiCore\Application\Ports\Commerce\CreditLedgerQuery::entriesFor`
- `commerce.reservations.authorize_dispatch` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::authorizeDispatch`
- `commerce.reservations.budget_preview` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::budgetPreview`
- `commerce.reservations.capture` (`commerce`): `AiCore\Application\Ports\Commerce\CommerceReservations::capture`
- `commerce.reservations.capture_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::captureV2`
- `commerce.reservations.record_overdraft_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::recordOverdraftV2`
- `commerce.reservations.refund_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::refundV2`
- `commerce.reservations.release` (`commerce`): `AiCore\Application\Ports\Commerce\CommerceReservations::release`
- `commerce.reservations.release_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::releaseV2`
- `commerce.reservations.renew` (`commerce`): `AiCore\Application\Ports\Commerce\CommerceReservations::renew`
- `commerce.reservations.renew_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::renewV2`
- `commerce.reservations.reserve` (`commerce`): `AiCore\Application\Ports\Commerce\CommerceReservations::reserve`
- `commerce.reservations.reserve_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::reserveV2`
- `commerce.reservations.status` (`commerce`): `AiCore\Application\Ports\Commerce\CommerceReservations::status`
- `commerce.reservations.status_v2` (`commerce`): `AiCore\Infrastructure\ControLLM\EdufyTarifflerQuotaDebitAdapter::statusV2`
- `content.passages.read` (`content`): `AiCore\Contracts\MaterialPassageReader::read`
- `identity.consent.read` (`identity`): `AiCore\Application\Ports\Identity\ConsentHistory::revocations`
- `identity.consent.read` (`identity`): `AiCore\Application\Ports\Identity\ConsentService::current`
- `identity.consent.read` (`identity`): `AiCore\Application\Ports\Identity\ConsentService::isGranted`
- `identity.global_grants.evaluate` (`identity`): `AiCore\Application\Ports\Identity\PrivacyReviewAuthority::authorize`
- `identity.principal.resolve` (`identity`): `AiCore\Application\Ports\Identity\StudentAgeReader::ageYears`
- `identity.principals.validate_run_delegation` (`identity`): `AiCore\Application\Ports\Identity\ActorPrincipal::accountIdForRun`
- `platform.erasure_review_source.requests` (`platform`): `AiCore\Application\Ports\Platform\ErasureReviewSource::requests`
- `platform.lifecycle_school_directory.read` (`platform`): `AiCore\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.partition_retention_port.account_groups` (`platform`): `AiCore\Application\Ports\Platform\PartitionRetentionPort::accountGroups`
- `platform.partition_retention_port.groups` (`platform`): `AiCore\Application\Ports\Platform\PartitionRetentionPort::groups`
- `platform.retention_hold_facts.skip_reason` (`platform`): `AiCore\Application\Ports\Platform\RetentionHoldFacts::skipReason`
- `platform.settings.snapshot_v2` (`platform`): `AiCore\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.actor_context.resolve` (`school`): `AiCore\Application\Ports\School\SchoolMembershipReader::inSchool`
- `school.actor_context.resolve` (`school`): `AiCore\Application\Ports\School\SchoolMembershipReader::schoolIds`
- `school.audience.resolve` (`school`): `AiCore\Application\Ports\School\CrisisStakeholderReader::recipientUserIds`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform, Identity and Billing Contracts; owns AgenTools, Loqum and ControLLM adapters.

## Authorization

`MaterialPassageReader` requires an explicit school/content `CallContext` with the current
student actor credential and configured `AI_CONTENT_URL/CREDENTIAL`. Content owns material
authorization and publication. The HTTP adapter checks entry/topic/revision/section and
actor/school/class/purpose bindings, text hash, UTF-8 and the 4096-byte bound. It preserves exact
nonavailability statuses and fails closed on wire errors; positive authority is never cached.
Legacy `SessionKnowledgePort` remains separately unavailable. Lesson Pack selection and
student journey integration are subsequent host work, not implied by this reader binding.

`Domain/Lessons/LessonIntent` owns the independent N2.1 preparation intent: a nonempty UTF-8
goal of at most 4000 Unicode code points and one of `explain`, `guide`, `check`, `practice`.
The goal stays user data. Mode instructions are fixed by Edufy and always include the existing
`SocraticPromptContract` floor; `full_solution` and unknown modes are rejected. This validates
deterministic preparation, not model output safety or an approved package profile/Lesson Pack.

`Application/Lessons/PrepareLesson` takes an explicitly actor-bound `MaterialPassageReader`
(resolve the existing binding with its current `CallContext`) and returns `PreparedLesson`.
It refuses a caller SQL transaction before owner IO, reads Content on every call, preserves
exact material status/provenance and propagates outage/authority failures. A prior preparation
is a read-time value, not a reusable disclosure grant; a later sensitive use needs current owner
checks. It writes no EducationSession, Turn/Run, inbox, provider or financial state and adds no
public route/admission. Package profile/runtime and student integration are deferred to the
existing plan's final package stage; legacy `BuildSessionContext` is unchanged.

`SessionLearningContext` owns the independent L.2 school self-study context on existing
`ai_sessions`: current user-declared goal/mode/checkpoint/next step and an expected revision.
It requires online unscoped Identity `ai` proof, actor=student=saved initiator, current School
membership and school `personal_data` consent on every read/update. It accepts no actor ID as
authentication and does not repurpose `ai.runs.*` delegation. Platform, staff/guardian acting-as
and unproven legacy null initiators are outside this slice. Session class/topic/module refs
remain immutable associations, not grants to read those owners' data.

Authorization preflight selects binding metadata only; private learning text is read after
current membership/consent authorization. Owner HTTP runs before the local row lock;
the locked write rechecks tenant/binding/credential
expiry, active status, absence of closure and exact expected revision. Same-value writes at the
current revision are no-ops; stale edits conflict and must read current state. Native JSONB shape,
revision and binding guards reject direct drift; used or erased revisions prevent schema rollback.
The existing interactive erasure clears learning text and advances revision while preserving
closure/financial custody. Data stays with the existing personal model and retention policy.
Checkpoint text is a user's statement, not mastery evidence, summary or automatic learner memory.

Persistence exceptions return a safe unavailable reason without SQL bindings/previous exception;
an unavailable reply requires a current read rather than an unconditional overwrite. Three
current owner reads are component preflight, not qualified ADR-007 synchronous/browser ingress.
No distributed atomic revoke guarantee is claimed across those reads. There is no new route,
session start, technical runtime, model call or package admission. Native session/enrollment/family
rows, exactly three closure/erasure capability approvals and erasure traversal are explicit test
fixtures; current owner replies/credentials/grants and Ai writes are real. L.2 validation evidence
is in the existing ECOSYSTEM-EVOLUTION plan; observations/handoff and full journeys remain open.

## Failure modes

### Provider availability

The real LLM/voice/interactive provider is absent. `FakeProviderGuard` rejects
concrete fake LLM, fake voice effects and recording-only transfers in production
with `production_fake_forbidden`; fake voice selection fails before consent IO.
Local fixtures remain available for isolated tests. This guard proves refusal,
not successful provider delivery or sandbox acceptance; no new provider product
was implemented as part of the architecture migration.

Native lifecycle declaration coverage reads the real chassis
`LocalLifecycleRegistry`: eight AI personal models have local retention policies
and erasure contours, registered in the required order. It does not invoke the
Platform traversal/purge/erasure workflow, whose separate delivery remains pending.

### Durable local session closure

`StartSession` saves the initiating actor from the trusted FSM argument. End/abort
policies compare the actual actor with that saved owner binding, including before
public idempotent returns; payload actor is not permission. Console-only expiry
uses a null system actor. Legacy unknown actors are not inferred. Close now writes
one operation and frozen snapshot in the FSM transaction without generation,
Commerce, output or profile IO. Unknown legacy custody is retained for an operator.
SQL protects used identity/snapshot/request, unresolved deletion and used-schema
rollback; K1 validates the added actor reference without foreign FK. Worker
admission/finalization are separate unfinished work, and pending historical
session tests remain pending. This local binding does not supply the deferred
cross-owner user/deferred principal protocol or outer actor authentication.

### Session worker recovery

`ai:sessions:process <schoolId>` processes at most100 due retained closures;
`ai:runs:work <schoolId>` separately executes their durable runs, then the next
closure pass finalizes known results. The explicit-school console follows the
existing worker deployment pattern; it does not enumerate unavailable global
lifecycle directory or run an LLM from HTTP/FSM. The request body, estimate and
operation are committed before reserve and reused after a lost task handle.
A unique local claim fences stale workers; bounded failures retain operator work.
Polling a known queued/running result does not replay its provider. Unknown
provider/payment state never manufactures completion, release or compensation.

Finalization matches school/student/initiator/session/operation/body/task, known
published completion and current payment/grant/personal consent before SQL locks.
Content preparation is also outside SQL. If a profile effect exists, the current
PersonalArtifactWriter operation encloses the local session lock, prepared profile
write, safety/audit/crisis outbox and finalized marker. Replay observes the marker,
including lost commit acknowledgment. Public close reads require current
attestation for free and paid personal results and apply safety without reporting
a second crisis/audit. The saved initiator is still checked first.

Native SessionLifecycle/Billing now use actual committed worker steps; former
foreign ORM fixtures become explicit Content/Commerce port facts. This proves
AI component behavior, not current foreign production owners, the deferred user
principal protocol, Platform global erasure traversal or a real provider sandbox.
The separate global lifecycle adapters retain their owner-approved unavailable
disposition. The earlier local-intent-only paragraph describes its checkpoint;
worker components now exist, while full AI owner acceptance still requires its remaining work.

### Static-review repairs (2026-10-16)

`StartSession` refuses an enclosing transaction before any owner observation.
Membership, consent, context and media selection precede the FSM transaction;
the guarded creation action consumes only the prepared mode. A supplied FSM
payload cannot bypass the existing trusted start boundary.

Run admission retains personal-data consent and immutable request references.
Before the first queued provider dispatch, `RunDataAdmission` observes current
consent/erasure and the worker observes the current Commerce grant outside SQL;
the locked task must still match the observed subject, agent and request.
Settlement recovery remains independent from permission for a new dispatch.
Unavailable facts retain the queued execution and its financial obligation.
These observations do not implement the deferred cross-owner actor protocol or
atomic revocation across owners. Used intent custody refuses destructive rollback,
including a pending reserve whose response was lost before task creation.

`CommerceReservationContourTest` exercises actual separate AI and Commerce apps,
HTTP adapters and runtime LOGINs, including same-operation replay and changed-body
refusal. It proves account-reference compatibility, not holder authorization,
the generic wire registry, or a real LLM/voice provider.

### In-flight reservation maintenance

`ai:runs:leases {schoolId?}` runs independently of `ai:runs:work`; the scheduler
starts it every minute in the background. An explicit school uses only its
already admitted intents. The all-school path reads the existing current
Platform acknowledgement over HTTP when `AI_PLATFORM_URL` and
`AI_PLATFORM_CREDENTIAL` are configured. Missing credentials or acknowledgement
fail closed. This directory is not historical membership or account authority;
operators must also run the explicit-school command for outstanding obligations
outside the current acknowledged list. Commerce transport continues to use
`AI_COMMERCE_URL` and `AI_COMMERCE_CREDENTIAL`.

The worker renews within 180 seconds of expiry using the existing 900-second
Commerce lease. `AiRunIntent.lease_maintenance` stores the baseline, per-command
operation identity, claim token and recovery/renewal budgets before HTTP. Status
precedes every attempt: a committed extension with a lost reply is adopted;
otherwise a still-live lease can retry only the same command/body. Competing
workers fence their local responses, while Commerce durably deduplicates the
command. SQL and delivery locks never enclose Commerce or provider IO.

Maintenance allows at most five renewals, five recoveries per command and one
hour from the original dispatch. These are bounded custody-maintenance windows,
not evidence that the provider remains alive. Dispatch and the stale-task sweep
respect that window for newly admitted paid executions. Expiry, exhausted
budgets or the deadline persist operator state and retain the task/slot and
Commerce hold; an uncertain call is never repeated or automatically released.
Unknown provider exceptions retain the existing reconciliation path.

Only the original provider call can persist a late confirmed response. It may
retire a lease/unknown-outcome operator marker and use existing capture/settlement
recovery, including an expired owner status; it cannot retire a binding or owner
terminal mismatch. Queued expiry still refuses dispatch. Used maintenance data
blocks destructive migration rollback even after a terminal intent state.

`RunLeaseRuntimeTest` uses real AI/Commerce/Platform runtime LOGINs, real Commerce
and Platform HTTP, and explicit controllable provider/current-grant fixtures.
It proves renewal recovery, stale fences, kills, competing reserve/debit/refund/
monthly reset, custody, owner outbox and AI audit/settlement behavior. Commerce
consume retains its existing ledger event and does not gain an invented audit
event. No real LLM availability, inbound `ai.runs.*` implementation, holder
admission, payout or complete reservation-maintenance/AI owner acceptance is claimed.

## Entry points

**Публичные порты.** `modules/ai/AiCore/src/Contracts/`; key ports: `AgentRunner`, `AgentRegistry`,
`LlmPort`, `VoiceSessionPort`, `CrisisReporter` and `SessionKnowledgePort`.

**Точки входа.** `modules/ai/AiCore/src/AiCoreServiceProvider.php`, agent runner, lifecycle jobs,
voice/tutoring services and crisis handlers.

## Tests

Run `tools/bin/suite ai AiCore <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module AiCore --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `KbPassageHostTest` (Content HTTP + Identity/School/Platform runtime integration), `AgenToolsContextTest` (SDK canonical JSON, fail-closed compiler/deployment access), `CrisisContourTest` (end-to-end crisis inbox delivery and receipt).

## ADRs

[ADR-009](../../../docs/architecture/decisions/school-processes.md) keeps existing
AiCore reports and their writer unchanged. A future source-authorized import into
SchoolOrg does not reinterpret historical `final` reports or transfer school approval to AiCore.

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28

Current Content disclosure for compiler (2026-11-04): `Infrastructure/AgenTools/ContentPassageAccess`
implements the pinned production `ContextAccess` SPI as a scoped decorator for one passage.
Callers supply the trusted base host policy, current MaterialPassageReader, original read and class;
there is no default permit policy or runtime cutover. Each build/finalize/reuse reads the owner again
and pins source bytes/revision/publication basis/audience proof, ignoring only observation time.
No-text denies the passage; unavailable owner propagates refusal. Metadata/identity mismatches
refuse before IO. SDK JCS/CanonicalHasher supplies canonical comparison.
Unit26/57 PASS (`s2000132720525` tuple-1 and `s2001592730487`); new real owner/compiler host4/43
PASS (`s2000132720525` tuple-2), including snapshot reuse and revoke during counting. Other
host/deployment/counting/snapshot policies are explicit fixtures; no full runtime or model proof.

Legacy run custody (N1.5, 2026-11-04): `Application/Run/RunIntentBinding` shares the existing
lease execution/task/intent checks with provider dispatch, settlement/reconciliation and captured
output proof. School/task/reservation/agent/account, exact credits and native operation/body
must agree; legacy null operation identity is preserved. A mismatch holds original custody for
operator attention before IO or local output; it never frees unknown money or repeats an effect.
This is a legacy invariant helper, not the future backend/epoch RuntimeBinding or a new ledger.
New8 actual Commerce/PG16 host cases, affected10 recovery host and10 application cases, pure
unit17 cases passed; source/input/receipt references are in the current plan validation map.

Reserve reconciliation (N1.5, 2026-11-04): parked `operator_needed` pending/unknown intents
are excluded in SQL before the100-row automatic queue limit. PostgreSQL `IS DISTINCT FROM`
preserves NULL reason eligibility without weakening the tenant SQL guard. Existing attempt
and29-day replay bounds remain; operator-held custody is untouched. Real Commerce lost-reply
recovery keeps the same operation/body/reservation behind100 parked fixtures (host1/30,
application3/21, `s2212203204316`). Initial starvation RED and rejected OR predicate are retained.
