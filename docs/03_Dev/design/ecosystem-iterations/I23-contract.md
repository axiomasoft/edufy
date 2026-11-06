# I23 prerequisite — H08 lifecycle delivery and recipient authority

Date: 2026-11-06. Evidence level: **design and static owner-source reconciliation only**.
Inspected Edufy HEAD: `23f23c4b79b92bc95262716c1a81d657c0231c42`.
Candidate: `edufy-eco-v2-I23-contract@67a3b2d23f9f`, executor round 1.

This is a bounded prerequisite for **I23 / H08**, retaining parent **N1.6 / L.2**
and the related **M.1 / M.3** obligations. It neither implements I23 nor approves
privacy policy, lifecycle authority, remote delivery or complete erasure. The
proposed protocol below is for owner adoption; logical fields, operations and
states are not new installed APIs, events, schemas or permissions.

## Entry, dispositions and evidence boundary

Required entry: [AGENTS](../../../../AGENTS.md), [START-HERE](../../../../START-HERE.md),
[Test Strategy](../../Test_Strategy.md), [current remaining](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md),
[delivery-packets](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md),
[orchestration ownership](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md)
and [I23 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I23.md).
The execution-input explicitly selects design-only `I23-contract.md`; the brief's
generic implementation and `I23.md` deliverable are not authority to change another
path, register tests or update the plan. No parent DoD, ledger prefix or prior evidence
is replaced. Native coordinator owns dependency receipts, run/check/registration state,
mandatory independent AGY Argon 4 review and commits; this document certifies none of them.

[I19 H08](I19.md#h08--consent-erasure-topics-and-expiry-notifications) is the retained
reconciliation, not an independently verified I19 native acceptance receipt here.
[State contracts](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md) and
[text journey](../22_TEXT_TEACHER_JOURNEY.md) supply adopted ownership/current-check/
financial-custody boundaries. Their older missing-reader statements do not override
the implemented current consent and Content passage slices.
[I12 prerequisite](I12-contract.md) supplies a compatible **proposal**, especially
OH2/OH3/OH4/OH5/OH6/OH8/OH9; these remain approval gates and are not adopted by reference.

| Label used below | Meaning |
|---|---|
| **Existing** | Inspected owner source or declared schema at the HEAD above. Test presence is separate from a run receipt. |
| **Reuse** | Keep the existing slice within its previously documented boundary; no unchanged GREEN rerun or new full acceptance claim. |
| **Proposed** | Technical obligations for separately admitted implementation, conditional on LD1–LD10. No new positive grant or numerical policy default. |
| **Missing** | Exact owner input/evidence absent from this assignment; dependent processing, disclosure or qualification stays unavailable. It does not prevent writing this prerequisite. |

Affected scenarios/consumers selected before validation: Platform coordination/directory/
policy/hold; Identity current principal/consent/privacy; AiCore personal artifacts,
interactive retention/closure/learning context and downstream runtime derivatives;
Content topic/material lifecycle; Community native source changes; Commerce expiry and
financial custody; Notifications recipient/category/native and external-intent lifecycle.
Documentation checks and manual V2 apply now. Runtime test discovery, ledger registration,
SQL/tenant/authority qualification, package integration and activation are future owning work.

## Actual owner contracts and retained gaps

| Owner / inspected source | Existing behavior and limit | I23 disposition |
|---|---|---|
| **Platform** [context](../../../../modules/platform/Platform/CONTEXT.md), [LifecycleCoordinator](../../../../modules/platform/Platform/src/Application/Lifecycle/LifecycleCoordinator.php) | `submit` pins owner/version commands and one open request per subject. An open same-purpose request is returned without comparing a changed scope. `dispatch` records local audit retention and marks commands `dispatched`/attempts/checkpoints; the loop invokes no remote recipient. `status` exposes pending owners and current commands. | **Reuse local custody; implementation gap** for actual remote dispatch/effect/status. Stable local command rows do not prove transmission or processing. Proposed replay must also bind exact scope/body, not merely subject/purpose. |
| **Platform authority** [PlatformHandlers.submit/status/ack](../../../../modules/platform/Platform/src/Presentation/Internal/PlatformHandlers.php), [coordination tests](../../../../modules/platform/Platform/tests/Feature/Lifecycle/LifecycleCoordinationTest.php) | Submit passes subject as `requestedBy`; ACK forwards `payload.owner` without comparing it with `request.caller.service`. Coordinator checks command owner/version against that supplied owner. The test configures a School caller and submits an Identity ACK. Service/operation admission and tenant isolation are not proof of requester or ACK-owner authority. | **Missing LD1**. Do not label that test positive owner-authentication evidence. Requester, worker, ACK producer and status reader need distinct current authority. No authority repair is implemented here. |
| **Platform inventory/schema** [LifecycleOwners](../../../../modules/platform/Platform/src/Domain/Lifecycle/LifecycleOwners.php), [ACK schema](../../../../contracts/platform/http/v1/lifecycle.ack.request.schema.json), [status schema](../../../../contracts/platform/http/v1/lifecycle.status.response.schema.json), [migration](../../../../modules/platform/Platform/database/migrations/2026_10_11_160000_lifecycle_coordination.php) | PINNED is identity/files/notifications/school/government/community/commerce/ai/public/moderation, plus local platform. Content is absent; ACK schema additionally permits academy. Unique request-owner-version and command-version ACK custody exist. Only `deleted`/`retained` are terminal; `held`/`blocked`/`uncertain` keep completion open. Existing ACK replay compares disposition, not all receipt fields; a different disposition conflicts. `finish` traverses the static commanded list, despite saved `required_owners`. | **Missing LD2** owner inventory/version compatibility and full receipt binding. Existing `completed` means only the implemented pinned-set calculation; it cannot certify Content, every derivative, external provider copies or all historical data. Same-command held→deleted is not an existing ACK update protocol. |
| **Platform traversal/policy** [LocalLifecycleSchoolDirectory](../../../../modules/platform/Platform/src/Infrastructure/Lifecycle/LocalLifecycleSchoolDirectory.php), [RunRetentionPurge](../../../../modules/platform/Platform/src/Application/Lifecycle/RunRetentionPurge.php) | Directory reads acknowledged school IDs, fails on missing/empty/ambiguous lists, and pins continuation to acknowledgment identity. Purge requires carrier readiness, known policies and no enclosing transaction; failed contours are reported. | **Reuse guards; missing LD3** actual current authoritative context inventory, complete traversal and upstream policy/hold delivery to each service. A School ACK list or a current snapshot is not a historical completeness proof or consent grant. |
| **Identity** [context](../../../../modules/identity/Identity/CONTEXT.md), [ConsentHandlers](../../../../modules/identity/Identity/src/Presentation/Internal/ConsentHandlers.php), [AppendOnlyConsentService](../../../../modules/identity/Identity/src/Application/Consents/AppendOnlyConsentService.php), [event schema](../../../../contracts/identity/events/identity.biometric_consent.revoked/v1.schema.json), [IdentityErasureHandler](../../../../modules/identity/Identity/src/Infrastructure/Erasure/IdentityErasureHandler.php) | Consent writes bind actor to validated principal; subject/type/school-scoped reads omit raw IP/user-agent/evidence. Consent/audit append atomically. Only platform `ai_video_biometric` revoke emits the existing event containing consent/student IDs. Local erasure deactivates/anonymizes the account and clears credential-related state; its report action is `deactivate`. | **Reuse current consent/auth and local erasure**. No general personal-data revoke/erasure cascade event or cross-owner completion receipt follows. Mapping local deactivate/anonymize reports to lifecycle dispositions needs adopted policy, not an invented `deleted` ACK. |
| **AiCore consent** [IdentityConsents](../../../../modules/ai/AiCore/src/Infrastructure/Clients/Identity/IdentityConsents.php), [RecordBiometricConsentRevocation](../../../../modules/ai/AiCore/src/Application/Interactive/Consent/RecordBiometricConsentRevocation.php), [ApplyBiometricConsentRevocations](../../../../modules/ai/AiCore/src/Application/Interactive/Consent/ApplyBiometricConsentRevocations.php) | Consent consumer rejects pending, malformed and mismatched evidence. Existing fenced biometric consumer records a deferred intent with inbox custody; after commit the worker rereads current consent. A delayed revoke does not override a newer grant. One automatic attempt leaves failure/interruption as visible unresolved operator work. | **Reuse** purpose-specific current-check/deferred-intent pattern, not a general cascade, automatic indefinite retry policy or completion receipt. `personal_data`, `ai_behavior_analysis` and biometric consent retain distinct meanings. |
| **AiCore lifecycle** [context](../../../../modules/ai/AiCore/CONTEXT.md), [provider](../../../../modules/ai/AiCore/src/AiCoreServiceProvider.php), [LocalDataLifecycleRegistry](../../../../modules/ai/AiCore/src/Infrastructure/Lifecycle/LocalDataLifecycleRegistry.php), [hold adapter](../../../../modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformRetentionHoldFacts.php), [partition adapter](../../../../modules/ai/AiCore/src/Infrastructure/Unavailable/PlatformPartitionRetentionPort.php) | Local policies/handlers are registered. Erasure-review HTTP reads are configurable; `forEachContext` throws CapabilityUnavailable, hold lookup/registration and partition purge/groups remain unavailable. Production capability guards are separate. | **Reuse declarations/current snapshots; missing LD3/LD4** remote traversal, policy/hold, approved subject map and authority. Endpoint configuration or local registrations cannot turn an unvisited context into zero candidates or a successful purge. |
| **AiCore effects** [AiErasureHandler](../../../../modules/ai/AiCore/src/Infrastructure/Erasure/AiErasureHandler.php), [InteractiveErasureHandler](../../../../modules/ai/AiCore/src/Application/Lifecycle/InteractiveErasureHandler.php), [AiSessionRetentionPolicy](../../../../modules/ai/AiCore/src/Infrastructure/Lifecycle/AiSessionRetentionPolicy.php) | Personal erasure requires human tombstone review, retains reviewed skeletons/lawful crisis evidence and anonymizes payloads. Interactive erasure clears learning text, advances its revision and clears VLM derivatives while preserving task references/spend. Nonpositive floor skips session deletion while retaining positive candidate counts. All require their actual admission/traversal. | **Reuse local effects**, never claim whole-subject removal. Preserve closure, money and legal custody. A missing floor/hold reply is not a zero-day policy; policy snapshot behavior is not authoritative upstream delivery. |
| **Content** [context](../../../../modules/content/ContentStudio/CONTEXT.md), [TopicResolutionAdapter](../../../../modules/content/ContentStudio/src/Infrastructure/Knowledge/TopicResolutionAdapter.php), [AI unavailable binding](../../../../modules/ai/AiCore/src/Infrastructure/Unavailable/ContentTopicResolutionUnavailable.php), [AI migration](../../../../modules/ai/AiCore/database/migrations/2026_09_19_100080_add_kb_topic_id_to_idt_knowledge_map.php), [lifecycle declaration](../../../../contracts/content/platform/v1/lifecycle.json) | Content has a local topic adapter; it does not install AiCore's remote binding. `kb_topic_id` is nullable without a foreign FK. Declared Content erasure retains publication/manifests and source/entry rows for stated audit bases. This is distinct from topic deletion. | **Missing LD5** actual authorized topic key/id read and topic-delete delivery. Preserve exact retained post-delete `kb_topic_id = null` predicate; neither Content SQL into AiCore nor a fabricated cross-service FK/event is allowed. |
| **Content / Community sources** [WithdrawKbRevision](../../../../modules/content/ContentStudio/src/Application/Knowledge/Publication/WithdrawKbRevision.php), [ChatomMessengerDriver.delete/hide/erase](../../../../modules/community/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php) | Existing Content withdrawal uses exact accepted local publication custody, durable tombstones and guarded cache/read invalidation; unknown custody refuses false ACK. Source legal-review gates already exist. Messenger delete/hide uses native message revision/channel authority; `erase` explicitly reports `platform_retention_and_erasure_authority_pending`. | **Reuse withdrawal/source-review; missing LD6** source current/change/replay and every downstream correction/delete receipt, including runtime/cache/recipient copies. Withdrawal, viewer delete, global delete, hide and erasure must retain distinct effects. |
| **Notifications authority/recovery** [context](../../../../modules/notifications/Notifications/CONTEXT.md), [EmitterOwnership](../../../../modules/notifications/Notifications/src/Application/Categories/EmitterOwnership.php), [intent schema](../../../../contracts/notifications/http/v1/intents.submit.request.schema.json), [ExternalIntentMachine](../../../../modules/notifications/Notifications/src/Application/Delivery/ExternalIntentMachine.php) | Authenticated caller/category ownership gates intent production; event producer comes from trusted registry/transport, not payload. External intents have caller-scoped operation/delivery-key replay/status, current contacts, per-recipient recovery and provider status reconciliation. But audience/visibility authorization observations are written from submitted fields; omitted `authorization_allowed` defaults true. | **Reuse mechanical replay/contact recovery; missing LD7** trusted recipient/object/purpose policy. A valid caller/category, recipient UUID, audience_ref or submitted boolean does not prove sensitive recipient authority. Contact reachability and canonical identity are not disclosure authorization. |
| **Notifications coverage/provider** [provider](../../../../modules/notifications/Notifications/src/NotificationsServiceProvider.php), [NotificationErasureHandler](../../../../modules/notifications/Notifications/src/Infrastructure/Erasure/NotificationErasureHandler.php) | Installed external provider is SandboxExternalDeliveryProvider; push/email/SMS drivers are unconfigured. Local erasure clears native inbox payloads and abandons native intents, including subject mentions; it does not traverse NotificationExternalIntent or its authorization/per-recipient/provider custody. | **Missing LD8** external-intent subject inventory, erasure/hold/tombstone/provider retention and actual provider acceptance/status/reconcile qualification. A scheduler or sandbox confirmation is not production delivery or remote provider erasure. |
| **Commerce / expiry recipients** [EscalateExpiredReservations](../../../../modules/commerce/Billing/src/Application/Gate/EscalateExpiredReservations.php), [SlotReservationRepository interface](../../../../modules/commerce/Billing/src/Infrastructure/Gate/SlotReservationRepository.php), [expiry schema](../../../../contracts/commerce/events/billing.reservation.expired/v1.schema.json), [routing](../../../../modules/notifications/Notifications/resources/event-routing.php), [ResolveRecipients](../../../../modules/notifications/Notifications/src/Application/Routing/ResolveRecipients.php), [listener](../../../../modules/notifications/Notifications/src/Infrastructure/Listeners/RouteDomainEventListener.php) | Producer expects task/agent/account/initiator, derives school from a school-held account, publishes and marks escalated in separate calls. A concrete SlotReservationRepository implementation/binding was not found in the inspected Billing source. Schema requires task/agent but permits absent/null initiator; billing recipient resolver requires initiated_by. `billing.reservation.expired` routes to billing; `aicore_billing` is another route. Generic event routing remains capability-gated after the crisis branches. | **Missing LD9** actual once-only producer, authoritative task/reservation/school/initiator mapping and current category/recipient policy. Pre-task durable reservations cannot fabricate a task/agent/initiator. No activation of generic routing or relabeling as aicore_billing is implied. |

### Existing narrow receipt to reuse without expanding its meaning

[DeliverCrisisInbox](../../../../modules/notifications/Notifications/src/Application/Crisis/DeliverCrisisInbox.php)
reads current legal representatives and canonical in-app contacts outside SQL locks,
then commits native inbox rows, E1 receipt and intent confirmation atomically.
[notifications.crisis.inbox_delivered v1](../../../../contracts/notifications/events/notifications.crisis.inbox_delivered/v1.schema.json)
means exactly those committed in-app records, with source/crisis/student/school binding,
1–100 unique parent IDs and owner `inbox_recorded_at`.
[ApplyCrisisInboxReceipt](../../../../modules/ai/AiCore/src/Application/Crisis/ApplyCrisisInboxReceipt.php)
matches that binding and records AI receipt observation once. AI `parent_notified_at` and
Notifications `inbox_recorded_at` are different owner observations, not source revisions.

Later context paragraphs and [CrisisContourTest](../../../../modules/ai/AiCore/tests/Feature/Crisis/CrisisContourTest.php)
document the real native owner-chain slice; earlier component/pending paragraphs describe
their earlier boundary. Preserve both histories. This is neither a new runtime receipt here
nor proof of human read, external channels, all prescreen-origin authority, ordinary handoff,
generic expiry routing or lifecycle completeness. Mandatory crisis stays independent of
optional generation/consent/preferences; do not make the proposed general protocol its gate.

## Proposed bounded authority protocol

LD1/LD4/LD7 must identify the authorized approving principals and current owner protocols.
The responsible module names below do not identify an approving person or supply approval.
Three authorities must remain separate:

| Decision | Required current owner proof | Insufficient substitutes |
|---|---|---|
| Request a subject lifecycle operation | Identity-authenticated principal or explicitly adopted institutional privacy authority; canonical subject and subject relationship; exact request purpose/action/context and policy decision; Platform request binding. | Subject copied into requestedBy; actor/role in body; ParentLink consent_given; generic school membership or consent read. |
| Execute/acknowledge a recipient effect | Authenticated producing service, admitted operation and command recipient; immutable accepted lifecycle custody bound to request/command/version/subject/context/purpose/policy; current execution/hold constraints. ACK owner must equal the authenticated recipient, or an explicitly approved narrow delegation. | Payload owner, user IDs, machine bearer alone, arbitrary extra producer grant, or a School caller claiming an Identity receipt. |
| Resolve recipients, disclose a notice or read status/evidence | Actual object/audience owner gives current recipient-specific purpose/action/context rights; Identity supplies current canonical account/relationship/contact facts; Notifications enforces category ownership, content minimization and current recipient checks. Status readers receive only their allowed metadata. | Reachable contact, prior audience_ref/revision, delivery receipt, visibility boolean, Teacher/Homeroom role, or report/transcript grants for another purpose. |

Proposed sequence:

1. Validate authenticated service/operation and trusted principal or deferred command origin
   before private IO. Read minimal selectors only; bind canonical subject, explicit school
   or separately authorized platform/private context, purpose and saved object associations.
   Null school is not an all-school or private-tutoring grant. Reject foreign scope/subject
   before loading text, provider/contact disclosure or sensitive persistence.
2. Obtain current policy/authority/consent/hold facts through actual owners, outside SQL.
   Persist only permitted minimal decision refs, policy versions and observation times.
   Missing proof is unavailable; actual deny is denied. Neither yields an empty success.
3. Commit exact request/command custody, local fence and durable continuation in a short
   owner-local transaction. Recheck local version/digest/subject/scope and the prepared
   decision's validity at commit. No HTTP, Files, Notifications or provider IO under locks.
4. Before later sensitive reads, provider IO, disclosure and owner effects, recheck the
   relevant current authority and local lifecycle fence. A stored check is no permanent
   grant. Owners must adopt freshness/race guarantees; independent reads are not atomic
   cross-service revocation. Missing required fence/current protocol closes that path.
5. Revoked browser credentials cannot be reissued by a worker's machine bearer. Separately
   admitted privacy execution custody may continue authorized cleanup and financial/status
   reconciliation after user logout/revoke without granting new disclosure. LD1 must define
   this service authority; cleanup must not require the very consent being withdrawn.

No new data processing/retention law or policy is selected. Existing paid task disclosure
can, under its current owner contract, become readable after a fresh regrant without another
capture. This is not permission to resurrect tombstoned observations, deleted source text,
expired disclosure or unapproved recipient copies. Those require LD4/LD6's explicit
restore/regrant rules, preserving I12 OH4/OH5/OH8 and legacy financial custody.

## Proposed event, command and receipt contract

Reuse the real owner outbox/inbox and
[FencedConsumer](../../../../packages/outbox/src/FencedConsumer.php): authenticated publication,
lease fence, gap/stale handling, dedup and atomic local effect **or durable deferred intent**
with transport ACK. Transport acceptance of deferred work is not its later domain completion.
Do not add a second runtime/inbox or treat a payload producer as authenticated provenance.

| Logical record | Proposed minimum binding; exact wire/version requires owner adoption |
|---|---|
| Source/lifecycle fact | Stable owner event ID/schema version and authenticated producer; subject/context/purpose; source namespace/kind/native ID and exact content revision; change kind/scope; command/request/causation refs where real; owner ordering/frontier and occurred_at. No transcript, credentials or raw consent evidence by default. |
| Recipient command | Stable request ID, request version, command ID, recipient owner/contour and recipient-inventory revision; canonical subject and explicit context; exact action/purpose; policy/authority/subject-map/hold refs; dependency/coverage manifest; canonical body digest and stable operation ID. Retries preserve identities/bytes. |
| Recipient custody receipt | Authenticated recipient; exact command/version/digest/subject/context/purpose; durable local accepted/deferred identity and owner recorded_at. This proves recoverable work, not deletion, invalidation, provider send or human delivery. |
| Recipient effect receipt | Same binding plus stable receipt ID, owner outcome revision, exact effect/contour/coverage manifest, processed frontier and policy revision; counts or unknown with reasons, lawful retained/held exclusions and basis; local committed outcome time and status/reconcile reference. No sensitive evidence body in a public/technical status. |
| Aggregate status observation | Request/version/inventory revision, expected versus observed recipients/contours, each command and latest authenticated outcome, unresolved/gap/held/blocked/uncertain owners, timestamps/deadline/escalation and coverage limitations. Counts are not zero when coverage is unknown. It is an observation, not an authority grant. |

The existing v1 ACK schema carries only owner/command/version/disposition, optional school_ids
and deleted_at. The richer bindings above **do not fit that schema**; no client may silently
send them on frozen v1. Platform/Identity/recipient owners must adopt compatible operations/
schemas and trusted request/receipt reads before implementation. Same ID with different
digest, scope, recipient, policy binding or effect must conflict, including same-disposition
ACKs with different evidence. Whole receipt equality cannot be inferred from disposition alone.

Dedup keys must identify one logical effect, not one retry's new event UUID or text hash:
request + version + recipient + contour/action + exact source/lifecycle revision, scoped to
the authenticated caller. The owner fixes canonicalization and key retention. Source content
revision, lifecycle command version, authority/policy revision, outcome revision and owner
observation times are distinct. No timestamp comparison substitutes for source ordering.

## Proposed remote delivery, outage and status/reconcile

| Stage / fault | Required local boundary and safe outcome | Recovery under the same custody |
|---|---|---|
| Accepted request, remote dispatch not yet attempted | Request, exact pinned recipient set/commands and durable continuation commit together. No claim of delivery. | Dispatch only the admitted recipient operation outside SQL; `dispatched` is an attempt observation until authenticated receipt/status. |
| Recipient accepted; reply/transport ACK lost | Recipient inbox/effect or deferred intent commits atomically; sender remains pending/unknown until evidence arrives. | Query owner status by the original command/operation/digest. Replay only under that owner's admitted idempotency protocol; never create a fresh erase/send ID to escape unknown. |
| Crash before versus after local commit | Before commit leaves no successful inbox/effect; after commit preserves it. Deferred worker outcome is separately visible. | Resume committed continuation or reapply idempotent local work; stale lease/worker cannot ACK or overwrite a newer version. Remote IO is never folded into the SQL transaction. |
| Owner unavailable, malformed reply, gap or unavailable current proof | Distinguish unavailable/unknown from denied and known rejection; keep affected use closed and command unresolved. | Bounded backoff/attempt budget/deadline adopted by LD10; then named owner operator custody with reason/last attempt/next action. No indefinite hidden retry, silent skip or successful empty purge. |
| Partial contexts/recipients; one held or blocked | Persist per-context/contour progress and exclusions. Do not report aggregate complete while required coverage or effects remain missing. | Resume only unresolved obligations. A complete approved empty inventory needs an owner completeness/frontier proof; current directory rejects empty ACK lists, so no existing empty-success claim. |
| Held→release, policy change, owner-set change | Existing first ACK is immutable; held/blocked/uncertain remain nonterminal. History and older commands stay visible. | LD2/LD3 must adopt an authorized successor request version/new command with explicit supersession and carried coverage; do not overwrite the old receipt or retry a conflicting disposition on the old command. Inventory changes cannot silently shrink pending owners. |
| Timeout/deadline exhaustion | Deadline is an operational escalation, not evidence of deletion, rejection or safe resend. Existing submit sets a 30-day SLA; this is not approval of every data/replay retention period. | Keep unresolved custody and exact reason; escalate to adopted owner/operator. A confirmed external/financial effect survives local timeout and rollback. |

Proposed status distinguishes request acceptance, transport custody, owner processing,
local exclusion/invalidation, verified owner effect, lawful retained exceptions, pending,
held, blocked, uncertain and operator-needed. These are logical views, not additions to
the current database enum. Existing status v1 cannot expose the richer manifest by itself.
An all-recipient terminal aggregate, if adopted, must say **completed for pinned scope
with declared retained exceptions**; it must never mean all historical data or provider
copies erased. A stale prior-version receipt may be retained but cannot complete the
current version. Protected status/read/replay itself needs current requester/service rights.

LD4/LD10 must supply approved page/batch/payload bounds, retry/deadline budgets, tombstone/
inbox/operation/status retention and replay/backup horizon. This document invents no values.
Tombstones and dedup custody must cover admitted redelivery/restore horizons or old data
must be quarantined pending authoritative rebuild. Replay after custody expiry is an explicit
unavailable/conflict/operator case, never a new clean request by default. Audit IDs, digests
and subject maps also need minimization; a digest may still identify personal data.

## Proposed correction/delete, erasure and expiry effects

### Source correction, deletion and subject erasure

Source owner commits its native revision/change and durable publication together. Recipient
authenticates the source and context, then atomically records an invalidation/use fence and
recoverable obligations. Delayed r1 extraction/acceptance/publication cannot cross a committed
r2/delete fence. Current source checks still prevent stale disclosure while delivery is late.
An ordering gap requires owning current status plus a complete replay/frontier; a snapshot
alone cannot certify that every deletion has arrived.

AiCore follows the approved subject/dependency manifest across candidate/contribution,
knowledge projection, summary/recommendation, session/VLM/learning context, task payload,
runtime context/index/cache and pending/already received copies. Each writer changes only
its own state and supplies its own effect receipt. Content and Community remain source
writers. No SchoolOrg→Journal SQL, cyclic module dependency or Content→AiCore SQL is added.
I12 OH5 still decides attribution/rebuild of legacy aggregates: do not blindly subtract
counters, double-apply closure deltas or reinterpret old zero/empty rows as complete evidence.

Correction creates explicit successor evidence and new acceptance where required; historical
execution is marked affected without pretending it used corrected input. Viewer-only delete,
global delete, moderation hide, material withdrawal and lawful subject erasure have separate
scope/purpose effects requiring LD4/LD6. Holds preserve only approved evidence and exclude
normal use/disclosure; hold release follows the approved pending purge, not resurrection.
Preserve reviewed skeletons/crisis/cross-border audit and financial reconciliation only under
their actual retained bases. A local anonymize/exclude report does not mean every copy deleted.

For Content topic deletion, LD5 must deliver an authoritative exact topic/revision tombstone
to AiCore. AiCore alone clears references still matching that topic, including duplicate/
reorder/rebind races, and acknowledges the exact original post-delete `kb_topic_id = null`
predicate for applicable rows. A later unrelated topic rebind cannot be nulled by an old
tombstone. Neither deleting a Content topic nor returning null on lookup proves this today.
Content source publication clearance remains narrower than processing/region/retention rights.
Files K2 EXECUTE is not document authority; scan is retired Q05 and is not revived here.

### Expiry notice: one logical obligation, truthful channel outcome

LD9 must first choose the actual event producer and whether a notice is mandatory, to whom,
under which category/purpose and for which terminal expiry/result state. Reservation expiry,
consent expiry, session retention expiry and material rights expiry are distinct triggers;
the existing Billing event does not implement a universal learning-expiry notice.

Proposed once-only production: in the owning expiry transition, atomically claim the exact
reservation/task lifecycle epoch and commit one durable notice obligation/outbox publication.
Use an owner-assigned stable logical notice key and exact task/agent/initiator/school binding;
the retry's event UUID alone is insufficient. Billing's separate publish/markEscalated calls
do not prove this invariant. Race expiry against result/capture/release using the actual
owning state/version; a late result stays in existing financial reconciliation. No second
capture/release, cancellation of a known obligation or fabrication of missing pre-task facts.

Notifications authenticates producer/category separately from current recipient resolution.
Before private notice persistence/disclosure and each send, actual owner authority must bind
subject/object/purpose, recipient and current visibility. Recheck after contact resolution;
revoked/merged/foreign recipients require the adopted policy, not trusting submitted UUIDs.
If the policy requires a notice but current facts are missing, retain unresolved work and its
owner; do not emit a successful notice to a guessed recipient or silently drop the obligation.

For a native inbox, an adopted receipt may prove one committed row per logical authorized
recipient. For external channels, persist per-recipient stable provider operation keys before
IO. Lost reply/unknown uses provider status/reconcile with those same keys; no blind resend.
One recipient confirmed does not confirm the rest. A merge cannot create a second external
effect for aliases, and an accepted unknown send cannot be replayed as a new canonical send.
Provider acceptance, provider-reported channel delivery, native inbox commit and human read
are distinct receipts; support/authority/retention for each must be supplied by LD7–LD10.
Existing ExternalIntentTest provider fixtures certify none of the missing live-provider facts.

Notification lifecycle coverage must explicitly include native payload mentions, external
intents/authorizations/recipient results/provider refs, pending and uncertain sends, retained
receipts and any external copies. Erasure stops new unapproved disclosure, purges/minimizes
per approved policy and reconciles already accepted effects without new sends. Provider
deletion that lacks an adopted API/receipt stays **unverified remote erasure** in status.

## Missing owner inputs and adoption gates

No actual approved instance of `confirmed_lifecycle_delivery_gaps` or
`current_recipient_authority_protocol` was supplied. This document proposes their contents;
it does not manufacture approval. Each affected future slice must obtain the applicable
inputs below, including exact issuer/version/decision/receipt references. Missing inputs
block that implementation/qualification; the design-only prerequisite can be delivered.

| Gate | Responsible owners and exact missing input/evidence | Dependent result kept closed |
|---|---|---|
| **LD1 — requester/recipient/status authority** | Platform + Identity/privacy authority and each recipient: adopted principal/action/subject/context/purpose matrix; permitted deferred service authority; authenticated caller→command recipient→ACK owner binding/delegation; current status/replay rights, revoke/freshness/race rules and actual owner ingress. Identify authorized approving principals. | Sensitive lifecycle submission, arbitrary ACK/status trust and general current_recipient_authority_protocol approval. |
| **LD2 — recipient inventory and receipt versions** | Platform + all affected owners, including Content and School/academy: approved complete per-purpose owner/contour inventory and version transition; persisted-set versus static-set semantics; compatible schemas for exact receipt/digest/coverage and held/release supersession. | Remote cascade/completion aggregate. Adding Content or changing frozen ACK v1 is a separate owning change, not authorized here. |
| **LD3 — traversal, policy and hold delivery** | Platform lifecycle/settings/hold + Identity/School context owners + consumers: actual remote dispatch/status protocol; authoritative context directory/frontier, paged continuation/completeness and historical/retained limits; versioned policy/hold/hold-release delivery; real admitted consumer bindings and receipts. | Retention P1–P4, real traversal/purge, erasure scheduling and hold decisions. Current snapshot/local declarations remain reusable. |
| **LD4 — privacy policy and derivative subject map** | Named Edufy privacy/lifecycle/safety approvers with Identity/AiCore/source/recipient owners: approved processing purposes and per-type consent behavior; canonical subject/dependency map; retention start/deadline, minimal audit/digest/tombstone, lawful hold/crisis/financial exceptions, restore/regrant and provider/region rules. I12 OH3/OH4/OH5/OH8 remain unresolved where consumed. | New sensitive persistence/model IO, generalized consent→erase assumptions, derivative purge/restore and all-context disclosure. No school role/ParentLink substitutes for policy. |
| **LD5 — Content topic boundary** | Content + AiCore, with current Identity/context authorization: actual topic key/id read and deletion/revision/replay/tombstone/status protocol; exact post-delete nulling and rebind race receipt; purpose/tenant rules and admitted bindings. | Knowledge binding P1/P2. No foreign FK or invented event. |
| **LD6 — source and downstream correction/delete** | Community/Messenger, Content, AiCore, actual runtime/index/cache and receiving owners, Platform lifecycle: current source authorization/revision, scope of delete/hide, change/frontier/gap/replay delivery; per-derivative status/effect receipts and recovery; I12 OH2/OH5/OH6/OH8 adoption where used. | Cross-owner source invalidation, ordinary handoff correction/withdrawal and full erasure. Native source mutation/local withdrawal is narrower. |
| **LD7 — notice category and recipient authority** | Domain producer/object owner + Notifications category owner + Identity/School relationship owners and privacy/safety approver: exact allowed current recipients and purpose/content, authority revisions/revoke races, canonical merges and mandatory/optional channel policy; actual recipient reads beyond submitted intent fields. | Sensitive expiry/external notices and general recipient protocol; crisis's approved narrow native floor stays intact. |
| **LD8 — external lifecycle/provider** | Notifications + Platform/privacy + actual provider owner: complete external-intent subject map, erasure/hold/receipt/provider-custody retention; actual provider submit/status/idempotency/reconcile/deletion capabilities, credentials and candidate-bound sandbox/live qualification as separately admitted. | Production external delivery/remote erasure claims; installed sandbox/unconfigured channels are insufficient. |
| **LD9 — once-only expiry producer** | AiCore + Commerce + Notifications and product/policy approver: exact expiry trigger/terminal race decision, task/agent/reservation epoch/school/initiator provenance (or an explicitly adopted pre-task notice), durable producer implementation and atomic transition/outbox; authorized category/recipient binding. | LearningExpiryNotificationTest outcome and required exactly-once logical notice. Retained financial recovery is preserved, not replaced. |
| **LD10 — operational and qualification admission** | Coordinator plus each delivery/receiving/operator owner: real I19 dependency register/check receipts; approved instances of both required I23 inputs and applicable LD1–LD9; bounded payload/page/retry/deadline/replay horizons, unavailable/unknown/operator escalation/runbook; registered tests, actual adapters/owner resources and candidate-bound results. Separate production/rollout approval. | Runtime I23/H08/full parent acceptance. Static V1/manual V2, fixtures or a proposed selector cannot supply these approvals. |

## Executable dependent negative and recovery scenarios

These are specifications for later owning test files, **not implemented tests or runs**.
All positive policy/authority fixtures must be labeled synthetic; they test mechanics only.
Production admission stays denied until actual approved owner inputs exist. No new tests
or ledger entries are authorized in this one-document write set.

Fixture notation: canonical learner S, school A, unrelated school B, request Q version v1,
recipient O, command C, source M@r1→r2, Content topic K, existing task T/reservation R and
logical notice N. Seed at least one affected derivative per named contour plus unaffected
S/B/other-subject controls. Use actual owning commands/HTTP/event relay and guarded PG16 for
SQL/tenant/revision/transaction/recovery claims. Capture pre/post rows or approved digests,
outbox/inbox/effect counts, operation/command/receipt IDs and unresolved status. Check denial
before sensitive IO using owner/provider call counters; use separate committed connections
for crashes/locks. No foreign SQL is an implementation shortcut.

| Scenario / gate | Given → action and injected fault | Required executable oracle and recovery |
|---|---|---|
| **S01 requester authority / LD1** | Submit Q for S using actor body alone, revoked principal, foreign school B and ParentLink/Teacher labels; separately remove the authority owner. | Denied/unavailable, no private text read or accepted sensitive work. Restore genuine current authority and exact scope, then one Q/command set. A subject copied to requestedBy never passes the negative case. |
| **S02 ACK owner and receipt integrity / LD1/LD2** | With a legitimate Identity C, send its ACK under School credentials; then vary subject/scope/version/command/digest and replay same disposition with changed evidence. | All forged/mismatched receipts refuse before ACK/effect/completion. Exact authenticated duplicate returns one outcome. This intentionally fails the current School-as-Identity acceptance behavior; it is future authority qualification, not current evidence. |
| **S03 request/body replay / LD1/LD2** | Repeat same operation/body; then reuse operation with changed purpose/school/scope/recipient set and submit changed scope for an already open same-purpose subject. | One request/effect for exact replay; changed body conflicts under adopted semantics. Concurrent creates preserve one lawful open custody. No acceptance based only on existing subject/purpose. |
| **S04 recipient coverage/version / LD2** | Include Content-dependent state; attempt all-current-pinned ACKs, missing Content/one contour, academy mismatch, old-v1 ACK after v2, and inventory shrink. | No full-scope complete with missing owner/contour or stale version. Valid v2 receipts complete only its approved manifest, with retained exceptions explicit and old history intact. |
| **S05 commit/transport/deferred crashes / LD3/LD10** | Kill before publication, after source commit, after recipient inbox+intent commit, after local effect and before ACK; replay duplicate and expired lease. | One source obligation, one recipient effect; deferred ACK never completes effect. Status finds original C after lost reply. Fenced worker changes nothing; outage retains pending/unknown, then same-custody recovery. |
| **S06 directory/policy traversal / LD3** | Seed platform and A/B contexts with old/fresh session+VLM rows. Test missing/empty/ambiguous ACK, invalid later page and changed acknowledgment mid-traversal; then real authorized zero/positive floor delivery. | No incomplete-success traversal. Zero floor preserves rows with positive candidate counts; positive floor deletes exactly expired VLM/session rows, preserves boundary/fresh/control rows and reports unvisited contexts unknown. Requires actual upstream policy and traversal, not the local snapshot fixture. |
| **S07 consent delivery and regrant / LD1/LD4** | Warm permitted use; revoke each applicable type/scope before/after result. Duplicate/delay revoke beyond regrant; make current read malformed/pending/down and kill a biometric worker claim. | New prohibited IO/disclosure stops, types/scopes never substitute. Existing biometric late revoke uses current decision; interrupted claim remains visible operator work. Fresh regrant follows approved semantics without resurrecting erased observations or repeating capture. |
| **S08 erasure review/hold/release / LD3/LD4** | Request erase with missing human tombstone review, then a lawful held artifact and unresolved contour; release hold via adopted successor version. | No automatic review bypass or complete erasure. Held content stays excluded, task/spend/closure and lawful evidence remain. After approved release same obligation purges permitted payload once; old ACK remains immutable, no held→deleted overwrite. |
| **S09 source correction race / LD6** | Derive summary/contribution/cache/handoff from M@r1; pause r1 extraction, commit r2 and duplicate/reorder its change, then release r1 result. | r2 fence prevents stale acceptance/disclosure; one invalidation obligation per derivative. New evidence binds r2 with fresh decision; projection/closure counters do not double. Time-only observation changes do not create a new content revision/contribution. |
| **S10 delete scopes/gaps/restore / LD4/LD6** | Separately viewer-delete, global-delete, hide, withdraw material and erase; drop change/ACK and restore an old snapshot/runtime cache after tombstone or replay-horizon expiry. | Only adopted scope effects apply; global-invalid evidence unusable. Missing frontier/receipt keeps incomplete. Rebuild/replay cannot resurrect text/contributions. Expired dedup custody quarantines/refuses instead of counting or disclosing old data anew. |
| **S11 real Content topic / LD5** | Actual Content read returns active K, answered unknown, outage; bind K in AiCore then delete K. Replay delete after one row rebinding to unrelated K2. | Real owner active/unknown differ from unavailable. Applicable original rows end with `kb_topic_id = null`, unaffected K2/control rows remain. No foreign FK/SQL; exact AiCore receipt after its local commit, no nulling claim from a Content delete alone. |
| **S12 outage and bounded operator work / LD10** | Recipient/hold/policy/status endpoint times out, returns malformed success, or remains down beyond adopted retry/deadline budget; restart workers. | Zero fabricated terminal outcomes, unknown counts remain unknown; original IDs/progress/failure reason persist. Exactly adopted retry budget, then named operator-needed custody; restored owners resume unresolved work without repeating confirmed effects. |
| **S13 expiry producer race / LD9** | At expiry threshold race T result/capture/release against expiry; crash after owner transition/publication before escalation marker, replay event, include R with no task/agent/initiator. | One adopted terminal decision and durable N keyed to actual lifecycle epoch, one logical notice. No duplicated publication obligation, guessed pre-task IDs or financial repeat/release. Missing notice facts produce explicit unresolved input, not a schema-valid invented task. |
| **S14 recipient/category denial / LD7/LD9** | Use valid producer bearer with wrong category; submitted authorization_allowed=true/recipient UUID alone; missing initiated_by, foreign recipient, revoked audience before send and revoke during contact lookup. | No sensitive notice/provider call on unproven authority. Current real owner recipient resolution is required after contact lookup; no guessed fallback. Restoring adopted authority yields one valid N and leaves other-school controls untouched. |
| **S15 partial/external unknown/merge / LD7/LD8** | Two recipients; provider accepts first then reply lost, second fails; restart/status outage; alias+canonical pair; revoke or merge while first send is unknown. | Same provider keys reconcile first without resubmit; second remains separately pending/failed/operator work per policy. No aggregate success from one receipt, no second send through alias successor. Native persistence/provider acceptance/human-read claims remain separate. |
| **S16 Notifications lifecycle / LD4/LD8** | Put S as native recipient and payload mention, external recipient and authorization/recipient-result/provider reference. Erase during pending and unknown send, with one lawful held receipt. | Approved map covers every required local contour; no new unapproved send, minimized/held custody explicit. Unknown accepted send is reconciled rather than resent. Missing provider deletion receipt remains unverified remote erasure, even after all local cleanup. |
| **S17 crisis preservation / affected regression only** | Disable optional generation/consent/preferences, revoke required contacts then recover; replay actual native receipt and substitute school/source/student. | Existing native inbox floor continues, unresolved until real current contacts; one inbox/E1/AI observation. Wrong receipt refused, duplicates preserve original observation; no external-delivery or human-read claim. Reuse unchanged CrisisContour evidence unless an admitted change affects it. |

The brief's `ConsentCascadeDeliveryTest|LearningExpiryNotificationTest` selector names
future qualification; neither test was found in the bounded owning test directories inspected.
Before future discovery register meaningful owner tests in
[active ledger](../../../../architecture/ledger/test-migration.json), then choose affected
consumers under [Test Strategy](../../Test_Strategy.md). Use
[tools/bin/suite](../../../../tools/bin/suite) scoped unit/application/integration selectors;
multiple tuples use sequential `--batch`, guarded PG16 and run-owned resources. Capture
actual tests/assertions/hashes/failures/exclusions. Empty/no-tests and synthetic positives
never qualify runtime authority. No full/image/release/model/upload/package campaign here.

## Reusable evidence references and documentary V2

Inspected tests below are **test exists/source inspected**, not checks executed in this run.
Historical receipt descriptions in contexts/ledger/assertion maps retain their original
limits; current I19 acceptance and complete runtime source-digest applicability were not
independently verified. Reuse them only for their actual predicates, not as new full H08 proof.

| Existing reference | Retained coverage / excluded claim |
|---|---|
| [TranscriptConsentHostTest](../../../../modules/ai/AiCore/tests/Feature/Boundary/TranscriptConsentHostTest.php) | Actual owner consent append-only revoke/regrant, scope isolation, faults and no HTTP under SQL; its historical native-channel refusal does not negate later accepted binding. No generic erasure delivery. |
| [BiometricConsentEventTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/BiometricConsentEventTest.php) | Deferred receipt/current ceiling, delayed revoke/regrant, adapter outage/malformed scope/transaction ordering and operator work; purpose-specific only. |
| [NativePersonalDataReviewTest](../../../../modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php), [original assertion map](../../../05_AI/personal-data-review-assertions.json) | Episode/history/exclusion/tombstone/hold/concurrency and production-denied boundaries. No approved whole-subject Platform dispatch/current requester authority. |
| [NativeInteractiveRetentionTest](../../../../modules/ai/AiCore/tests/Feature/Lifecycle/NativeInteractiveRetentionTest.php), [retention P1–P4](../../../05_AI/interactive-retention-assertions.json) | Local snapshot/zero floor/expired rows/retained evidence/interactive erase and native task custody. Actual Platform traversal, upstream policy and production erasure remain open. |
| [NativeKnowledgeMapMaterialBindingTest](../../../../modules/ai/AiCore/tests/Feature/NativeKnowledgeMapMaterialBindingTest.php), [binding P1/P2](../../../05_AI/knowledge-map-material-binding-assertions.json) | Explicit topic/consent consumer facts and unavailable production port; actual Content lookup and exact post-delete null predicate stay open. |
| [KbRevisionWithdrawalTest](../../../../modules/content/ContentStudio/tests/Feature/KbRevisionWithdrawalTest.php), [KbSourceRightsLifecycleTest](../../../../modules/content/ContentStudio/tests/Feature/KbSourceRightsLifecycleTest.php) | Revision/tombstone/reorder/replay, audit rollback/cache outage, native review/current cache gates and denied Files SQL/K2. No general topic-delete/remote derivative completion or all-purpose rights. |
| [ExternalIntentTest](../../../../modules/notifications/Notifications/tests/Feature/ExternalIntentTest.php) | Caller/category admission, body replay/conflict, provider-fixture lost-reply/restart/partial/revoke/merge handling. Submitted authorization fixtures and sandbox provider do not approve current recipients or live delivery. |
| [CrisisContourTest](../../../../modules/ai/AiCore/tests/Feature/Crisis/CrisisContourTest.php) | Existing narrow native owner chain, real receipt, contact revoke/recovery and duplicate invariants. No universal expiry/human-read/external-provider or prescreen-origin closure. |

Manual **V2** reconciles each H08 gap above to actual owner code/schema and retained
decisions, identifies LD1–LD10 owners/approvals, and specifies S01–S17 executable negative/
recovery oracles. Its verdict is documentary reconciliation only. No runtime scenario,
policy approval, live provider receipt or I23/H08 completion is inferred. Local verification
checks repository links, document structure/scenario/gate coverage and diff whitespace;
the final document digest binds the candidate in the executor report. No setup/generation
or runtime suite is required for this design-only change.

V1 is reserved for the conductor and was not run here. The inspected validator's ordinary
structural check does not validate this document's content; `--deliverable` expects the
catalog-selected design/reconciliation `I23.md`, outside this write set. Coordinator owns
that output/validation routing decision; this prerequisite cannot silently change the brief,
catalog, acceptance command or plan. Missing approvals/dependency receipts stay explicit,
and registering this artifact must not register I23 as implemented or close parent outcomes.
