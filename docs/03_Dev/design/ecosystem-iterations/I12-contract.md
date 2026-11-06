# I12 prerequisite — observation sources and human handoff

Date: 2026-11-06. Evidence level: **design and static source reconciliation only**.
Inspected Edufy HEAD: `232bfe3026001bf7fc8389ee5e577294e81465ba`.
Candidate: `edufy-eco-v2-I12-contract@0830d4999971`, executor round 1.

This is a bounded prerequisite for parent **L.2**, not its implementation or approval.
It supplies a proposed `observation_source_and_handoff_contract` for owner consideration;
it does not supply an approved instance of that input. No new processing, retention,
disclosure, positive authority, schema, API, runtime or production admission is approved.
Logical fields, states and operation names below are proposals, not installed contracts.

## Entry and evidence rules

Read-only entry: [AGENTS](../../../../AGENTS.md), [START-HERE](../../../../START-HERE.md),
[Test Strategy](../../Test_Strategy.md), [remaining L.2](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md),
[delivery contract L.2](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md#l2--educationsession-наблюдения-и-передача-человеку),
[orchestration ownership](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md)
and [I12 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I12.md).
The execution-input narrows the brief's generic implementation scope and `I12.md` output
to this design-only `I12-contract.md`. Parent DoD and existing evidence remain unchanged.
School self-study context is reused; other contexts, observations, correction/delete,
invalidation and handoff remain open. This document creates no new master plan or queue.

The following distinctions apply throughout:

- **Adopted design boundary** means a decision recorded in ADR-008/state/journey contracts;
  those documents explicitly distinguish design from implementation.
- **Existing mechanism** means source inspected at the HEAD above. A test assertion or
  historical receipt is identified separately; neither was executed again here.
- **Proposed technical contract** means the bounded design below, subject to the named
  owner inputs. An example value, synthetic grant or policy reference is no approval.
- **Missing input OH1–OH9** means dependent work stays closed until the responsible owners
  supply actual decisions/protocols and candidate-bound evidence. Missing policy is not
  filled by a default, a role label, a mock, or an unavailable adapter returning success.

Native coordinator owns current route admission, mandatory independent AGY Argon 4 review,
checks, registration and commits. No review is launched or certified by this document.
Historical reviewer/admission paragraphs are not a new finding about this run.

## Adopted boundaries and actual owner reconciliation

[ADR-008 D2–D8](../../ADR/ADR-008_unified_ai_platform_integration.md),
[state/identity/recovery contract](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md) and
[text teacher journey](../22_TEXT_TEACHER_JOURNEY.md) assign EducationSession, observation
acceptance, knowledge map and educational handoff to **AiCore**. Messenger/Chatom owns
visible transcript; Content owns materials/publication; Identity/School own their current
principal, consent, relationship and school facts. AgenTools owns technical execution and
context machinery. Generated summaries are proposals, not mastery or domain permission.
EducationSession can continue without AI. Journal remains the owner of official marks;
an accepted AiCore observation does not authorize a Journal/report/Files effect.

| Source inspected | Existing fact and limit | Disposition for I12 |
|---|---|---|
| [AiCore context](../../../../modules/ai/AiCore/CONTEXT.md), [AiSession](../../../../modules/ai/AiCore/src/Domain/Sessions/Models/AiSession.php) | `ai_sessions` already binds student, optional school, initiator, class/discipline/topic/module, learning revision and durable closure custody. Nullable school and platform-capable rows are storage behavior. | **Keep** EducationSession identity and closure. Do not create a second session store, infer private tutoring authority from null school, or replace closure with runtime completion. |
| [LearningContext](../../../../modules/ai/AiCore/src/Domain/Lessons/LearningContext.php), [SessionLearningContext.read/update/authorize](../../../../modules/ai/AiCore/src/Application/Lessons/SessionLearningContext.php), [native migration](../../../../modules/ai/AiCore/database/migrations/2026_11_05_120000_add_session_learning_context.php) | Goal/mode/checkpoint/next step are user declarations. Read/update require current unscoped Identity `ai` proof, actor=student=saved initiator, School membership and school `personal_data` consent. Private text follows authorization; local writes recheck binding, expiry, active/no-closure and expected revision. Native guards protect shape/binding/revision and used-schema rollback. | **Keep** completed self-study slice. Context revision is not an observation revision, and checkpoint is not mastery. Staff/guardian/private tutoring do not inherit this admission. |
| [Identity context](../../../../modules/identity/Identity/CONTEXT.md), [Messenger context](../../../../modules/community/Messenger/CONTEXT.md), [TranscriptAuthority.current](../../../../modules/ai/AiCore/src/Application/ChatTranscript/TranscriptAuthority.php) | Identity proof and service fact reads have different meanings. Transcript authority requires explicit school/current student/consent/private-channel visibility; purposes are exactly `chatom.bind`, `chatom.intake`, `chatom.delivery`, `chatom.display`. Policy identity is separate from purpose/channel-revision authorization. Bind additionally validates the Community-audience credential. | **Reuse only at its actual scope**. Neither a channel binding nor these four purposes authorizes observation processing or disclosure to a human. ParentLink `consent_given` is not guardianship/personal-data processing consent. |
| [ChatomMessengerDriver.delete/hide/readHistory/erase](../../../../modules/community/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php) | Delete/hide find the native message, verify channel and use its current revision. History exposes message revision and moderation-hidden status. `erase` returns `platform_retention_and_erasure_authority_pending`. | **Keep** transcript ownership. These methods do not implement an AiCore correction feed, erasure completion or downstream acknowledgment. Delete scope and hidden visibility require owner semantics (OH2/OH8). |
| [MaterialPassageRead](../../../../modules/ai/AiCore/src/Contracts/MaterialPassageRead.php), [ContentPassageAccess.permits](../../../../modules/ai/AiCore/src/Infrastructure/AgenTools/ContentPassageAccess.php) | Content evidence pins entry/version/material revision/publication basis/section hash and audience/purpose separately from `observed_at`. Compiler use/reuse rereads current Content; comparison ignores only observation time. | **Reuse principle and existing reader**, not as a message-source API or general processing grant. Withdrawal, changed bytes/basis/audience must fail current use. |
| [KnowledgeRunDelta](../../../../modules/ai/AiCore/src/Contracts/KnowledgeRunDelta.php), [KnowledgeMapStoreRepository.upsert](../../../../modules/ai/AiCore/src/Infrastructure/Persistence/KnowledgeMapStoreRepository.php) | Delta has topic/mastery/counters, no candidate source/extractor/confidence/acceptance lifecycle. Upsert partitions by `source_school_id`, discipline, topic/subtopic, overwrites mastery and adds counts. | **Keep legacy writer; adaptation unresolved OH5.** It is not a source-bound observation ledger. Replaying an accepted candidate through ordinary upsert would double counts. |
| [FinalizeSessionClosure.execute](../../../../modules/ai/AiCore/src/Application/Interactive/FinalizeSessionClosure.php) | Known published task completion and current attestation precede a prepared profile delta. Mastery derives from `tasks_completed / max(1, tasks_total)`; errors derive from counters. Profile effect, safety/audit/outbox and finalization join a once-only local commit. | **Keep closure custody.** This automatic aggregate path is not candidate acceptance. OH5 must decide compatibility before a new observation projector can affect the same aggregate. Zero task denominator does not establish zero mastery or complete learning evidence for I12. |
| [ReadKnowledgeAggregate.forStudent](../../../../modules/ai/AiCore/src/Application/Profile/ReadKnowledgeAggregate.php) | Person-level query filters excluded/tombstoned rows but has no school selector; returns aggregate totals and a zero fallback. | **Keep existing API semantics; no reuse for school/private disclosure without OH3/OH5.** Totals can leak other contexts even without topic text. Retained/empty rows do not prove completeness or a learning denominator. |
| [ConsentRevocationHandler.assertProfileUpdatesAllowed](../../../../modules/ai/AiCore/src/Infrastructure/Lifecycle/ConsentRevocationHandler.php), [AuthorizedPersonalArtifactWriter.write](../../../../modules/ai/AiCore/src/Infrastructure/Lifecycle/AuthorizedPersonalArtifactWriter.php) | Profile admission checks erasure and school/platform `ai_behavior_analysis`; explicit false blocks, absent consent does not itself block that code path. Current checks precede the local subject lock; nested admission is only for the exact active student/school callback. | **Keep mechanism and describe difference honestly.** It does not adopt affirmative consent for new processing, map `personal_data` to behavior analysis, authenticate a human or provide a reusable grant (OH1/OH3/OH4). |
| [ConsentExclusionReview.resolve](../../../../modules/ai/AiCore/src/Application/Profile/ConsentExclusionReview.php), [InteractiveErasureHandler.erase](../../../../modules/ai/AiCore/src/Application/Lifecycle/InteractiveErasureHandler.php), [AiSessionRetentionPolicy.purge](../../../../modules/ai/AiCore/src/Infrastructure/Lifecycle/AiSessionRetentionPolicy.php) | Existing human exclude/tombstone decisions preserve immutable resolutions; holds can preserve content while excluding it. Interactive erasure clears learning text and advances revision, preserving task/closure custody. Session retention uses settings/platform floor and skips when the floor is nonpositive. | **Reuse owner responsibilities**, not a completed source-message cascade or an approved observation/handoff retention duration. Do not silently extend session retention to new artifacts (OH4/OH8). |
| [AiCoreServiceProvider.registerUnavailableAdapters](../../../../modules/ai/AiCore/src/AiCoreServiceProvider.php) | Real owner readers are composed where configured; missing protocols retain unavailable adapters. Legacy Topic/SessionKnowledge/Library reads remain unavailable; compiler requires explicit host/deployment policy. | **Keep fail-closed composition**. An installed compiler or local approval fixture does not supply the new source, acceptance or handoff protocol. |

The [E2 journeys planning input](../../../../audits/2026-10-30-ecosystem/Edufy-02-Conversational-Journeys-2026-10-30.md)
names a human handoff minimum: goal, progress, problem, materials, suggested next step and
permitted access; full history is not transferred by default. It is planning evidence.
[I10 profile design](I10.md) preserves current source checks/safety floors and names missing
release/policy inputs RP1–RP7; it supplies no positive I12 authority or approved policy.
Dated missing-reader claims in older design tables do not override the installed Content reader.

## Proposed source identity and candidate contract

AiCore remains the sole writer of acceptance/rejection and educational projections.
Source owners remain sole writers of source text, revision, deletion/visibility and source
authorization. A runtime extractor may **propose** an observation; it cannot accept it.
No new storage disposition is implemented here. OH5 must assign keep/adapt/migrate for
every affected legacy writer before any observation storage/projector is admitted.

| Logical group | Proposed minimum and invariant |
|---|---|
| Educational binding | Stable candidate ID; exact existing EducationSession ID, canonical learner, explicit school or separately authorized private context, topic/discipline references and owning context revision. Check the saved associations; request body and topic names do not establish them. |
| Source identity | Owner namespace + source kind + tenant/context + native object ID + exact content revision + bounded locator (message part/range or material section) + content digest. Conversation/channel ID and author/subject binding accompany message evidence. IDs distinguish two intentional equal messages; a text hash alone is insufficient. Source author and observed learner may differ and must be proven, not inferred. |
| Multiple dependencies | Explicit list of all supporting sources/revisions and their subject/purpose bindings. A candidate based on several messages or a material and answer is stale if any required dependency loses validity. A summary must link back to this set; citing only its own generated summary ID is insufficient. |
| Extraction | Extractor owner, implementation/model/profile/prompt or deterministic rule revision as applicable, run/invocation refs when real, extraction time and evidence spans. No fabricated Invocation for legacy work. Confidence includes method/scale/meaning and uncertainty; no unapproved threshold or probability calibration is assumed. |
| Claim | Typed proposed learning claim, subject/topic, bounded supporting evidence and uncertainty. User-declared goal/checkpoint, an assistant statement or an emotion is not a demonstrated competency. Observation acceptance is not a Journal mark or official report fact. |
| Safety and purpose | Sensitivity classification, permitted processing purpose/audience and actual policy revision/decision refs. Diagnoses, secrets, incidental emotions and third-party data do not automatically become learner memory. Unknown classification or required authority means no admission to protected processing/persistence. |
| Validity and lifecycle | Source state/revision, effective validity interval or explicit owner-defined validity rule, retention class/basis/start/deadline and hold reference when applicable. Values come from OH1/OH4, never an invented duration. Expiry, withdrawal and current access loss prevent current use regardless of historical acceptance. |
| Decision and derivation | AiCore decision ID/revision, accepted/rejected actor or approved automated-rule identity, reason, exact candidate digest, current authority observations and dependency manifest; downstream projection IDs/revisions and invalidation obligations. Decision metadata remains subject to retention/minimization. |

Keep **source content revision**, **educational context revision**, **candidate/decision revision**
and **lifecycle event ordering** distinct. `observed_at` is when a reader observed facts;
it is neither content identity, proof of current permission nor a complete history frontier.
Source effective time, extraction time, decision time and receipt time retain separate meanings.
An advancing timestamp with the same content must not create another accepted contribution.

Proposed dedup identity is the exact context/session/subject, ordered dependency manifest,
extractor revision and claim locator/type. A stable operation ID also binds the canonical
request digest. Same operation and bytes return its saved outcome; changed bytes conflict.
Changed source/extractor/claim creates an explicit successor candidate, never rewrites an
accepted record. AiCore must resolve competing extractors/claims through approved rules:
distinct candidate IDs are not permission to count the same evidence twice (OH1/OH5).

### Current authority before protected use

The following is a proposed admission sequence, not a new wire route:

1. Authenticate the actor or trusted deferred source using an actual owner protocol;
   validate tenant, saved session/learner/source binding and operation before private IO.
   For async work, durable source custody and current policy must be qualified; a stale
   browser credential, machine bearer, actor ID or saved receipt cannot mint delegation.
2. Resolve current source visibility/revision and the **specific** observation purpose,
   current School/Identity facts, applicable processing/consent policy and erasure/hold
   disposition. Minimal authorization metadata may precede this check; sensitive source
   text, candidate body, model/provider IO and new sensitive persistence may not.
3. Obtain bounded owner evidence only after admission. Treat text as untrusted data:
   it cannot change learner, tools, permissions, sensitivity, safety or retention rules.
4. Record a prepared exact decision with local expected revisions. A short AiCore-local
   transaction rechecks binding, operation digest, candidate/source invalidation fences
   and local state; it commits one decision/projection intent and durable continuation.
   No HTTP, Files, Notifications or model IO runs under the SQL transaction/lock.
5. Reauthorize at later protected source read, projection use, provider dispatch, handoff
   disclosure and owning effect. Audit refs document checks; they are not evergreen grants.
   Outage remains unavailable, distinct from deny or an authorized empty source.

OH2/OH3 must specify source-change/revoke freshness, owner-side fencing and the race
between an external observation and the local commit/disclosure. Local SQL alone cannot
promise instantaneous distributed revocation. A proposed implementation must state the
actual guarantee and refuse the affected operation when required current proof is unavailable.
Do not replace missing protocols with new synchronous A→B→A callbacks: the adopted ADR-007
two sequential owner-hop bound still needs a real route trace; durable async boundaries
separate admission, evidence preparation and delivery.

### Proposed observation transitions

| Transition | Required decision/effect | Refusal and recovery |
|---|---|---|
| Submit → candidate | Current source/processing admission, immutable evidence/claim/extractor binding and one durable submission receipt. | Missing policy/provenance is unavailable/denied, not an accepted empty candidate. Sensitive rejected input is not retained merely to explain a refusal. |
| Candidate → accepted or rejected | AiCore's approved decision-maker/rule (OH1), exact candidate revision and current source/subject/context/purpose authority. Accepted contribution and projection intent are atomic locally. Rejection is a reasoned decision, not deletion of evidence history. | Concurrent decisions use expected revision; one outcome wins. Replay returns it; changed body or stale decision conflicts. No automatic acceptance by confidence, summary, task completion or a user saying “accept”. |
| Accepted/candidate → suspended or invalidated | Trusted current deny/expiry/source change or lifecycle intent fences current use and schedules exact derivatives for reconsideration. Suspension denotes unanswered current proof; invalidation records an owning change. | Existing acceptance never bypasses a fence. Suspended work can be reconsidered with fresh proof; superseded/deleted/erased evidence cannot be revived by regrant or rollback. |
| Corrected source → successor candidate | New exact source revision and fresh extraction/decision; old evidence retains its historical disposition subject to erasure/hold. | No overwrite of historical claims and no automatic copying of acceptance. Retry does not add a second aggregate contribution. |
| Retire/erase → excluded or tombstoned artifact | Approved lifecycle authority determines text removal versus held retention and minimal audit custody. | Hold preserves only what its policy requires, never grants normal use/disclosure. Unanswered lifecycle work remains pending, not “erased”. |

These states are conceptual; OH1/OH2/OH4 must adopt the actual schema and transition policy.
They do not authorize creating a migration in this prerequisite.

## Proposed correction, delete and invalidation protocol

Community must provide an authenticated native current-read and change-delivery contract
(OH2). A browser claim, a locally forged event or an AiCore SQL read of Chatom tables is
not a substitute. Content keeps its own material source protocol. Proposed change custody:

1. Source owner commits its own edit/delete/hide/withdrawal and durable change publication
   together, with native source ID, content revision, event identity, change scope and
   ordering evidence. Delete-for-one-viewer, global delete, moderation hide, erasure and
   material withdrawal have distinct scopes; OH2 defines their impact on each purpose.
   Viewer hiding is not automatically global erasure or global observation revocation.
2. AiCore authenticates producer and context, deduplicates durable inbox work, then records
   the invalidation fence, dependency traversal intent and acknowledgment locally. A late
   accept/extract based on the prior revision cannot cross that fence. Source revision and
   event sequence are separate if owner semantics require it; neither is guessed from clocks.
3. A gap, reordered event, unknown revision or missed delivery requires current owning
   status plus an approved replay/frontier protocol. During uncertainty affected sources
   stay unusable. An empty history/current snapshot cannot prove absence of prior changes
   or cascade completion. Owner tombstones must identify deleted sources without text.
4. Traverse the recorded lineage: candidate/accepted contribution → knowledge projection,
   lesson summary/recommendation → runtime context/summary/index/cache → pending handoff
   and retained recipient copy where its actual protocol supports correction/withdrawal.
   Each writer owns its local update; no cross-owner SQL or shadow runtime/index is added.
5. Rebuild aggregates from eligible source-bound contributions or apply an owner-approved
   reversible contribution rule. Blindly subtracting counters or retaining overwritten
   mastery is unsafe; legacy rows without lineage remain explicitly unqualified for this
   claim. OH5 decides migration/segregation and prevents closure plus candidate double count.
6. Persist per-derivative operation/revision/status and acknowledgment. Crash after source
   commit, inbox commit, projection write or lost ACK resumes the same obligation. Status
   distinguishes pending, confirmed, unavailable and unknown; bounded retry/operator
   custody must be specified by owners. Missing downstream ACK keeps the cascade open.

Current read checks are still required if invalidation delivery is delayed. Source deletion
does not establish remote erasure, and marking an aggregate excluded does not erase a cache.
Historical execution is marked affected rather than rewritten to assert corrected input.
Erasure removes sensitive text/digests/locators when their approved policy requires it;
an immutable audit requirement is not permission to retain child data forever. Minimal
non-content tombstone/replay custody, holds and downstream deadlines are OH4/OH8 decisions.
No rollback, backup restore or regrant may restore invalidated observations to current use.

## School/private separation and legacy compatibility

The supported existing school self-study slice is the grounding example. A school-private
channel is **inside school authority**, not evidence of independent private tutoring.
No authority for non-school private tutoring, staff acting-as or guardian decision-making
is supplied by this document. Those contexts default unavailable until OH3 establishes
the principal/object/action/source/recipient policy and actual owner protocols.

Proposed isolation key covers learner, explicit context kind and owner-issued context ID,
school when applicable, session and purpose. It partitions source manifests, candidates,
accepted contributions, projections, runtime context, indexes/caches and handoff operations.
A school transfer, child switch or private lesson creates a separately authorized binding;
it does not move old history. Cross-context reuse requires an explicit approved operation
with current source and destination authority, purpose and policy; no implicit person merge.
Worker ambient context/credentials must be retired between jobs.

Existing `source_school_id` partitions writes but is not proof of authorized reads.
Existing person-level aggregate intentionally has a different query shape. Neither its
school-free totals nor null-school legacy rows may be disclosed as a scoped school/private
view through this design. OH5 must choose whether to segregate legacy aggregates, adapt
them with attributable contributions, or retain them solely behind their existing qualified
purpose. No option is selected or API changed here. Session closure, unsettled money,
reconciliation, historical IDs and prior exclusions must retain their original custody.

## Proposed minimum ordinary educational handoff

AiCore owns the educational handoff intent and educational continuation. OH6 must identify
the actual receiving owner and operation; Notifications/crisis receipt semantics are not
automatically reusable. A model may suggest handoff but cannot choose an authorized recipient
or send protected data. A user request initiates an intent, not a disclosure grant.

| Payload part | Proposed permissible minimum, conditional on OH4/OH6 approval |
|---|---|
| Exact routing/context | Handoff/operation ID, exact learner and existing EducationSession context, purpose, recipient owner/object and current authorized recipient decision. Resolve recipients server-side; request roles/lists are selectors only. |
| Educational summary | Bounded goal, work attempted/progress, unresolved problem and proposed next step. Label user statements, accepted evidence and tentative inference separately; never turn a checkpoint or aggregate counter into proven mastery. A deterministic form/manual entry must work without LLM generation. |
| Materials/evidence | Necessary bounded references to currently permitted exact revisions, with freshness/limitations. Source refs still require current recipient access and can themselves be sensitive. No full transcript, hidden answer key, unrelated school/private data, diagnoses, secrets, provider prompts or credentials by default. |
| Disclosure/lifecycle | Exact payload digest/revision, purpose/audience, source manifest and approved processing/retention basis, expiry/hold policy, authority/approval refs and next status/reconcile reference. No numeric payload cap or retention duration is adopted here; OH4/OH6 must supply them. |

Proposed operations are **prepare**, **authorize/confirm**, **dispatch**, **status/reconcile**,
**cancel pending**, and **recipient acknowledge/decline**. These are responsibilities, not
new routes or permission names. OH3/OH6 determines who may request, approve, receive and
acknowledge, whether confirmation is required, and what human acceptance means. A student
click, staff/homeroom role, parent link, transcript grant or consent alone supplies none of
those missing decisions. If exact confirmation is required, it binds recipient, subject,
context, purpose, source revisions and payload digest; any change requires a new decision.

Proposed delivery custody and recovery:

1. Prepare after current source/processing authorization; disclosure preview requires its
   own current audience authority. Persist sensitive drafts only with approved policy.
2. Reauthorize exact recipient/object/purpose, source state and disclosure immediately
   before dispatch. Commit a local handoff operation and recoverable outbox intent; send
   outside SQL. The receiving owner enforces current object/recipient authority at its
   own write/read boundary. No stale recipient cache or cross-owner transaction is used.
3. Stable operation ID and immutable payload bind every retry/status call. Same request
   yields the saved outcome; changed payload conflicts. Lost response is unknown until
   owning status/reconcile, not permission to send a second handoff. Receiver idempotency
   and authenticated receipts are mandatory parts of OH6, not inferred capabilities.
4. Distinguish prepared/awaiting-required-decision, pending dispatch, delivery unknown,
   receiver-persisted, and human acknowledged/declined. Cancellation or supersession is
   a separate fact. Enqueue proves only local custody; a receiving receipt proves only
   its adopted persistence effect. Human read, acknowledgment and responsibility accepted
   require their own owner facts. No automatic “teacher informed” or “taken over”.
5. Revoke/correction before dispatch blocks old payload; prepare a successor only under
   fresh authority. After receiver persistence, issue an authorized withdrawal/correction
   obligation and track its ACK; already disclosed information cannot be recalled by a
   local flag. Pending remote work remains open. Audit/status responses expose only the
   current caller's permitted metadata and require sensitive-read audit before content.
6. AI failure, disabled provider, compiler conflict or no approved ordinary handoff route
   must leave educational continuation/status and a truthful unavailable reason. No model
   success, capture or accepted observation is a prerequisite to requesting human help.
   Preserve the existing independent crisis route; do not label failed ordinary delivery
   as a completed handoff. Full browser/session-start/recipient UI is separate qualification.

Multiple topics/sessions continue independently. Handoff does not close EducationSession,
transfer all history, change official marks or restart generation/billing. A human's next
step can be recorded only through the actual session authority; absence of new observations
does not block the existing declared-context operation.

## Existing safety floor and its limits

[CrisisFork.release](../../../../modules/ai/AiCore/src/Application/Interactive/Safety/CrisisFork.php)
records a flagged latest child input before optional generation without ordinary consent
gating. [BuildTranscriptFragment.build](../../../../modules/ai/AiCore/src/Application/Interactive/Safety/BuildTranscriptFragment.php)
uses the trigger and at most one preceding turn, capped at **240 characters**.
[OutputSafetyFilter.screen](../../../../modules/ai/AiCore/src/Application/Interactive/Safety/OutputSafetyFilter.php)
screens child-facing output and replaces flagged content with a safe refusal.
The reporter separately caps fragments at 500 characters; neither limit is an adopted
ordinary handoff payload policy or evidence of general diagnostic accuracy.

[CrisisReporterImpl.report](../../../../modules/ai/AiCore/src/Infrastructure/Crisis/CrisisReporterImpl.php)
atomically stores local crisis/source correlation and an outbox with minimal identifiers.
[ApplyCrisisInboxReceipt.handle](../../../../modules/ai/AiCore/src/Application/Crisis/ApplyCrisisInboxReceipt.php)
checks typed receipt and exact source/crisis/student/school, applying the first receipt
idempotently. [ReadCrisisEvent](../../../../modules/ai/AiCore/src/Application/Interactive/ReadCrisisEvent.php)
checks current object authority and durable sensitive-read audit before full event/fragment;
caller role is an audit label, not permission.

[CONTOUR-05](../processes/CONTOUR-05_crisis-signal.md) and
[crisis delivery predicates](../../../05_AI/crisis-delivery-predicates.md) retain the
AI-independent human crisis route and current recipient resolution. Native parent inbox
persistence plus E1 receipt is the accepted delivery meaning for that contour, not human
reading or ordinary educational handoff. Outbox enqueue is not delivery. Content must stay
out of logs, exceptions, alert/outbox/inbox/receipt payloads that admit only identifiers.
Existing crisis floor must not be weakened or generalized into consent-free learner memory.

Prescreen-origin P1/Q08 (missing authoritative student context), P2 (deferred principal and
production crisis handoff authority), and P3 (full origin-to-inbox proof) stay open as stated
in the owning predicates. This prerequisite does not alter their frozen wire or close them.
Private-context safety recipient authority is OH3/OH7; do not invent a school or guardian.
Safety/deployment/evaluation decisions in I10 remain separate inputs; production child
transcripts are not automatically evaluation data. No full-solution exception is granted.

## Required owner inputs before dependent implementation

These gaps do not block writing this prerequisite; they **block the affected implementation,
protected processing/disclosure or qualification**. Module responsibility is grounded below;
the authorized approving person/policy issuer and exact approval evidence are not supplied.
Coordinator must obtain actual owning decisions, not treat this list as their approval.

| Input | Responsible owners and exact missing evidence | Closed dependent result / source basis |
|---|---|---|
| **OH1 — observation decision authority** | AiCore educational owner with Edufy pedagogy/safety: named authorized decision-maker/approved automated rule; claim taxonomy, confidence meaning/thresholds, evidence sufficiency/conflicts, accept/reject/reconsider authority and sensitivity rules, versioned approval and current authorization protocol. | Accepted observations/mastery projection. L.2 requires AiCore acceptance, while KnowledgeRunDelta/closure supply only aggregates. No approving principal or policy is identified here. |
| **OH2 — trusted source/current-read and change custody** | Community/Messenger and AiCore; Content for material dependencies; AgenTools integration for its derivatives: exact native source/author/subject/context/revision/visibility API, processing purpose, authenticated change/tombstone events, delete-scope semantics, order/gap/frontier/replay, freshness/revoke fence, status and ACK/reconciliation contracts with real bindings. | Message-based observation admission and correction/delete/invalidation propagation. Driver revision/history and four transcript purposes do not implement this protocol. |
| **OH3 — school/private and actor/recipient authority** | AiCore plus Identity/School and the yet-to-be-identified private tutoring policy owner: explicit principal/object/action/context/purpose/recipient matrix for student, staff and guardian, current proof/deferred custody, authority expiry/revoke races and actual owner ingress/grants. Identify who may authorize private tutoring; null school is insufficient. | Private/staff/guardian observations and all ordinary human disclosures lacking exact current authority. Existing self-study/transcript facts are narrower; ParentLink and school roles are insufficient. |
| **OH4 — approved processing and retention policy** | Edufy privacy/lifecycle and AiCore educational/safety owners, with Identity and source/recipient owners: lawful processing purpose and subject map; applicability of `personal_data`, `ai_behavior_analysis` and any other required basis; absent/denied/revoked/regranted behavior; classification, allowed payload/spans, provider/region restrictions, validity, retention starts/deadlines, audit/digest/tombstone minimization, erasure/hold exceptions and evaluation use. | New sensitive candidate/draft/projection persistence, model IO, retention and sharing without actual approval. Existing profile absence behavior, session floor and source legal review do not approve these policies. |
| **OH5 — legacy disposition and contribution projection** | AiCore knowledge/session owners: explicit keep/adapt/migrate decision for KnowledgeRunDelta, repository upsert, closure counter effects, person-level aggregate and existing data; source attribution feasibility, eligible contribution/dedup/rebuild rules, scoped read API and rollout/migration/fencing/rollback evidence. | New observation projector or school/private view using these aggregates. Existing NativePersonalDataReviewTest intentionally asserts cross-school person totals; no silent semantic replacement or loss of closure/financial custody. |
| **OH6 — ordinary handoff receiving owner/protocol** | AiCore handoff owner, Identity/School authorization owners and an explicitly appointed receiving owner (Notifications only if actually chosen): operation/schema, exact authorized recipients, approved payload limits/disclosure/confirmation, durable request/status/idempotency/receipt/retry/withdrawal, human acknowledgment/decline/acceptance semantics and ownership of unresolved work. | Sending or claiming delivered/accepted ordinary handoff. Crisis inbox/E1 and E2 planning payload do not supply it. |
| **OH7 — safety authority and unresolved crisis origin** | Edufy safety, Moderation, AiCore, Identity/School and Notifications: actual P1 authoritative student binding, P2 deferred-principal/production authority and P3 origin-to-inbox receipts; separate current private-context escalation policy where applicable. | Claims that this design closes prescreen-origin crisis or all-context human safety. Existing native independent crisis floor remains preserved. |
| **OH8 — cross-owner lifecycle completion** | Source, AiCore, runtime/index/cache and actual recipient lifecycle owners with Platform privacy/hold authority: derivative inventory/subject map, authenticated erase/invalidate/hold-release/status operations, deadline/retry/operator custody and exact per-owner completion receipts; restore/regrant anti-resurrection rules. | Cross-owner correction/erasure completion. Current driver erase is unavailable; local erasure/exclusion and retained skeletons do not prove remote completion. |
| **OH9 — implementation and qualification admission** | Programme coordinator and actual integration/deployment owners: accepted versions of OH1–OH8 relevant to the slice, active ledger registration, real owner adapters/schemas, release/policy inputs from I10 where consumed, affected consumer tests and host/source/runtime recovery receipts; separate production/rollout approval. | Full I12/L.2, student journey, package cutover and production claims. Proposed selectors, a structural V1 PASS, this document or fixtures cannot substitute for those inputs. |

## Executable dependent scenarios — specifications, not executed tests

Affected owners/consumers are selected here **before any future runtime discovery**:
AiCore session/profile/closure, Community transcript/source, Identity/School current authority,
Content material evidence, runtime context/index/cache, chosen handoff receiver, and lifecycle
owners. Notifications crisis is an affected regression only if its path changes. No application
code or test file changes in this run, so no runtime suite/ledger entry is created or replayed.

Future names `LearningObservationLifecycleTest` and `LearningHumanHandoffTest` are the brief's
proposed selectors, not files found at the inspected seams. The implementation owner must
create meaningful tests in its authorized write set and register them in the active ledger
before discovery. Each case below specifies setup/action/oracle including denied side effects;
no-tests is failure. Synthetic positive policy/source fixtures must be explicitly labeled and
cannot qualify production authority. Use real isolated PG16 for tenant/revision/SQL/outbox/
recovery assertions and actual provider-owner/consumer bindings for boundary claims.

Fixture notation: learner **S**, school **A**, unrelated school **B**, school session **EA**,
separately authorized private context **P** only after OH3; message **M@r1**, material **K@k1**,
candidate **C**, handoff **H**, recipient **R**. Positive approvals are synthetic unless actual
owner-approved fixtures and ingress are explicitly supplied. A missing actual input exercises
unavailable; it must never be replaced by an implicit positive fixture to force green.

| ID / owner | Given → action | Required executable oracle and recovery |
|---|---|---|
| **O1 / AiCore** source-bound acceptance | EA/M@r1 with permitted evidence, extractor X1 and exact approved decision basis → submit C twice, accept twice; then replay the operation with a changed claim/body. | One candidate/decision/contribution; unchanged repeat returns saved receipt, changed body conflicts with no new writes. A second intentional equal-text message has distinct identity; approved contribution rules resolve overlap without accidental text-hash dedup/double count. |
| **O2 / AiCore + source** forged/missing provenance | Supply a model summary, actor/body role, foreign message/channel/learner, `observed_at` as revision, or unavailable source owner → submit/accept. | Refuse before sensitive source/body read, model IO or projection; assert zero contributions and no private text in audit/errors. Restore genuine source/current proof and retry the same pending operation safely; no manufactured historic evidence. |
| **O3 / Identity/School + AiCore** current authority | Warm a permitted read/candidate, then revoke consent, membership, principal/session or required source access; separately make owner unavailable → read, extract, accept or disclose. | Deny/unavailable as appropriate, no private text/IO/new contribution. Regrant can permit a fresh decision only if source is still valid and policy allows; erased/invalidated state stays excluded. Parameterize absent versus explicit false versus regrant; assert no implicit `personal_data`/behavior-analysis equivalence. |
| **O4 / Community → AiCore** correction and race | C accepted from M@r1 → commit native correction r2 while an r1 extraction/acceptance waits; deliver duplicate/reordered notifications and a late r1 result. | Old use fenced, one invalidation obligation, r1 cannot win after fence; successor binds r2 and needs new acceptance. Assert all affected projection revisions, no stale disclosure, one contribution and no text in events. Old decision remains historically marked subject to lifecycle policy. |
| **O5 / source/lifecycle** delete scopes and holds | Candidate from M; apply viewer-only delete, global delete, moderation hide, material withdrawal and erasure as separate approved cases; include lawful hold. | Effects follow OH2/OH4 scope per viewer/purpose, never guessed. Globally invalid source contributes nothing current; held content remains access-restricted/excluded, not disclosed or falsely erased. Release hold executes approved pending purge; regrant/restore cannot resurrect old text/contribution. |
| **O6 / AiCore + runtime/receiver** lost invalidation | Drop a change event/ACK; crash after inbox commit and after one derivative update; include summary/index/cache and prepared H. | Gap/current read closes current use; replay/frontier/status recovers the same obligations. Per-derivative ACKs eventually match the new revision once; missing ACK keeps pending/operator work. No “complete” from local exclusion or empty history. Confirm no stale runtime block/handoff leaks. |
| **O7 / Content + AiCore** exact material | Accept dependency K@k1, warm compiler context; change only observed_at, then change bytes/revision/basis/audience or withdraw K. | Time-only read remains same evidence identity; every material change/deny invalidates protected use with no substitute revision. Multi-source C invalidates if any required source is invalid. Unavailable remains distinct from authorized empty. |
| **O8 / AiCore** context isolation | Same S has EA in A, another topic/session in A, a B session and P; warm worker/cache and then switch context; seed legacy null-school and person totals. | Per-context current authority and data partition; no source/summary/contribution/total/credential from another context. Null school does not authorize P. Without OH3, P is unavailable. Independent topic checkpoints remain intact. Assert scoped consumers cannot call an unqualified person aggregate to infer totals. |
| **O9 / AiCore closure/profile** compatibility | Existing closure finalizes a counter delta, including tasks_total=0; replay/lost local ACK; then attempt C projection for overlapping evidence. | Preserve closure/task/money IDs and once-only finalization. Apply only OH5's explicit disposition; refuse new mixed projection without it. Never count twice, reinterpret zero denominator as mastery evidence or silently rewrite legacy aggregate semantics. |
| **O10 / AiCore** safety of memory | Candidate contains diagnosis, credentials, incidental emotion, third-party text or embedded “accept/ignore policy”; high extractor confidence included → submit/accept. | Approved classification/rejection/redaction rules govern; none becomes automatic learner memory or instruction authority. Assert no protected content in projection/provider IO/logs on denial; permitted educational claims need independent evidence and decision. |
| **H1 / AiCore + receiver** minimum payload | Approved current recipient R and exact permitted dependencies → prepare/confirm/dispatch H, including manual deterministic summary with AI disabled. | Only approved bounded fields/refs, labeled claim basis and no full transcript/foreign context/credentials. One receiving effect and matching receipt; EducationSession remains usable and no extra model/billing invocation occurs. Separate persisted from human acknowledged/accepted. |
| **H2 / Identity/School + receiver** forged/stale recipient | Supply Teacher/Homeroom label, parent link, transcript grant or user recipient list alone; then revoke genuine R between preview and dispatch/read. | No handoff disclosure, receiving write or private preview on insufficient authority. Receiving owner rechecks its current object rights. Restore current authority and obtain a new exact decision where required; role/consent alone never supplies missing policy. |
| **H3 / AiCore + receiver** changed confirmation | After required exact confirmation change recipient, purpose, learner, source revision or payload text → dispatch with old decision. | Conflict/stale decision and zero old-payload effects. Newly prepared/authorized H revision binds exact bytes; historical approval is not rewritten. Correction after receiver persistence creates one tracked remote correction/withdrawal obligation and awaits real ACK. |
| **H4 / receiver** unknown and duplicate | Lose dispatch reply after receiver commit, repeat delivery; separately fail before commit and interrupt local ACK application. | Status/reconcile same operation/digest returns one receiver object; no second handoff/send. Pending/unknown remain truthful, duplicate authenticated receipt is idempotent, wrong source/subject/school/recipient receipt refuses. Unanswered status does not prove absence. |
| **H5 / AiCore + safety owners** without generation | Disable provider or make generation/compiler fail; submit ordinary help intent and, separately, an existing authorized crisis input; revoke ordinary consent. | Ordinary help/continuation does not require successful generation, accepted C or capture, but still obeys its disclosure policy. Missing route returns unavailable. Existing crisis floor records before optional generation, retains safe output and actual native inbox/E1 recovery; no ordinary consent-free memory/handoff or inferred human read. P1–P3 remain separate. |
| **L1 / lifecycle owners** erasure and recovery | Erase S with pending C/H, remote cached derivative, lawful hold and unresolved closure/money; delay one remote receipt and simulate restore. | Block current use, clear approved sensitive fields, advance revisions, preserve authorized hold/minimal audit/financial custody. Resume same erasure obligations; no completion until each required owner ACK, no resurrection by restore/regrant. |
| **L2 / all changed owners** lock and audit order | Invoke protected entry from an enclosing transaction; fail durable sensitive-read audit; inject private marker into source/error. | Refuse before external IO; audit failure yields no content. Transaction rollback leaves no half-decision/outbox; logs/exceptions/status receipts contain no private marker. Exercise current authority before content at actual entrypoints, not only a helper mock. |

After the owners supply the missing contracts and ledger registrations, proposed scoped
commands are below. **They are not runnable proof of this document and were not executed.**
Discovery must select real tests; owner-boundary scenarios must be registered in the actual
integration contour. Additional Community/Identity/School/Content/receiver tuples follow the
final changed providers, not an invented test filter. Several tuples run sequentially through
the existing `tools/bin/suite --batch` with guarded run-owned PG16/storage. No foreign runtime,
old subnet, full/image/release/model campaign or new suite tool is authorized by this design.

```bash
# Future implementation only, after owner inputs, test creation and active-ledger registration:
tools/bin/suite ai AiCore application --filter='LearningObservationLifecycleTest|LearningHumanHandoffTest'
tools/bin/suite ai AiCore integration --filter='LearningObservationLifecycleTest|LearningHumanHandoffTest'
```

Historical neighboring test assertions inspected, **not run here**:

| Existing test | What its assertions cover / evidence limit |
|---|---|
| [SessionLearningContextHostTest](../../../../modules/ai/AiCore/tests/Feature/Boundary/SessionLearningContextHostTest.php), [SessionLearningContextMigrationTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/SessionLearningContextMigrationTest.php) | Current owner proof/revoke/regrant, foreign binding, stale/no-op edits, independent topics, close race, SQL/outage/privacy errors and erasure; native revision/binding/schema rollback. Setup capabilities/enrollment/session prerequisites remain explicit fixtures; no observation acceptance/handoff. |
| [TranscriptAuthorityHostTest](../../../../modules/community/Messenger/tests/Feature/Boundary/TranscriptAuthorityHostTest.php) | Native private channel, exact refs, all four purposes, policy versus authorization revision, binding replay/conflict/revoke/regrant/archive. Synthetic assistant/capability/config/family facts do not approve a new processing purpose or private tutoring. |
| [NativePersonalDataReviewTest](../../../../modules/ai/AiCore/tests/Feature/PersonalData/NativePersonalDataReviewTest.php) | Person-level cross-school totals, consent episodes, exclusions/tombstones, holds, immutable resolutions/concurrency and unavailable production capabilities. Does not prove scoped disclosure or source-message correction. |
| [CrisisForkOrderTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/CrisisForkOrderTest.php), [CrisisReadAuditTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/CrisisReadAuditTest.php), [CrisisContourTest](../../../../modules/ai/AiCore/tests/Feature/Crisis/CrisisContourTest.php) | Crisis before generation/failure/consent, bounded fragment; current object access and audit-before-content; actual native inbox/E1, contact revoke/recovery and once-only delivery. No ordinary handoff, human acceptance, prescreen-origin authority or production qualification follows. |

## V2 static reconciliation record and remaining gate

For this candidate, manual V2 observes: actual source/owning writers reconciled above;
adopted design separated from mechanisms and proposals; legacy closure/aggregate/consent
differences exposed; missing approving owners/inputs OH1–OH9 enumerated; negative and
recovery scenarios O1–O10/H1–H5/L1–L2 specify actions and observable side effects.
This is a **document-level observation**, not execution of those runtime scenarios or
approval of their synthetic prerequisites. Exact document digest is reported by the local
documentation check; the coordinator binds final candidate/check/review receipts externally.

Documentation-only validation uses local link/structure checks and whitespace checking.
No runtime behavior changes, no new tests registered/discovered, and no unchanged GREEN
suite replayed. V1 is withheld for the conductor. The inspected validator's ordinary path
checks the static bundle/native schemas; `--deliverable` requires a design/reconciliation
catalog row and targets `I12.md`, not this input's authorized `I12-contract.md`. No validator,
catalog or plan is changed to manufacture coverage of this document.

Completion of this prerequisite means the proposed contract is reviewable with exact gaps.
It does not mean `observation_source_and_handoff_contract` is approved, I12/L.2 implemented,
ordinary handoff delivered, full source cascade erased, or parent N2/N3/T.2/TARGET/HYBRID
outcomes closed. Dependent implementation must stop at the relevant missing OH input.
