# I26 prerequisite — student session start and continuation

Date: 2026-11-07. Evidence level: **design and static source reconciliation only**.
Inspected Edufy HEAD: `3b4aab1f67da0da1f14f56e7849e147dbb38f132`.
Candidate: `edufy-eco-v2-I26-contract@30f3ecba39d3`, executor round 1.

This document proposes the missing `student_session_start_continuation_contract` for
owner consideration. It supplies no approved instance, installed student workspace,
new wire API, policy, runtime qualification, browser evidence or production approval.
**I26 implementation, I12 implementation and OH1–OH9 remain open.**

## Scope and evidence vocabulary

Required entry sources are [AGENTS](../../../../AGENTS.md),
[START-HERE](../../../../START-HERE.md), [Test Strategy](../../Test_Strategy.md),
[remaining outcomes](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md),
[delivery N1.6/N2.2/L.2](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md),
[orchestration ownership](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md)
and the [I26 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I26.md).
The execution-input explicitly narrows that implementation brief to this prerequisite
and authorizes `I26-contract.md`, instead of the brief's generic `I26.md` output.
No parent DoD, plan, evidence prefix, application, test or ledger is changed.

Parent N1.6 retains current identity, consent and object checks plus deferred-source
custody; its isolated auth BFF is already delivered. N2.2 still requires conversation
beside material/task, goals, sources, truthful pending/unknown/failed/completed states,
continuation, context switching and accessible handoff. L.2 still requires independent
topics, observations with source/decision/lifecycle custody and human help without AI.
This prerequisite closes none of those complete runtime outcomes or N2.3/N2.4/C3 gates.

Throughout this document:

- **Existing** means inspected source at the HEAD above; inspected test assertions and
  historical receipts are separate from tests executed for this candidate.
- **Adopted design** means the ownership, identity and recovery boundaries in
  [state contracts](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md),
  [text journey](../22_TEXT_TEACHER_JOURNEY.md) and the accepted
  [I12 prerequisite](I12-contract.md). Design acceptance does not approve its missing inputs.
- **Proposed** means the UI/technical obligations below, conditional on owner adoption.
  New route names, fields and states are not installed schemas or permission names.
- **Missing** means the exact owner input in SC1–SC8 or OH1–OH9 is absent from the
  inspected seams. A dependent implementation stays unavailable/blocked at that gate;
  mocks, role labels and a structural check cannot supply approval.

The coordinator owns native admission, mandatory independent AGY Argon 4 review,
acceptance, registration and commits. This executor launches no review and certifies no
current reviewer availability. Historical launch failures are not a finding about this run.

## Reconciliation with installed source

The source references below are relative to this document and bound to the inspected HEAD.
Line anchors identify the closest definitions; assertions describe source, not a new run.

| Ref / inspected owner seam | Existing behavior | Consequence for I26 |
|---|---|---|
| S1 — [student README](../../../../apps/student/README.md), [manifest](../../../../apps/student/service.json), [routes:12](../../../../apps/student/routes/web.php#L12) | `kind=bff`, `modules=[]`, `db.schema=null`, no SQL capabilities. Browser routes are `/`, Identity csrf/login/session/logout and the `community`/`ai` auth exchange/current routes. Manifest dependencies are Identity exchange/validate only. Auth defaults off. | Keep presentation and opaque credential custody. No installed school/topic/session/message/history/checkpoint/status adapter; no browser session API follows from the local AiCore API. No AiCore imports, owner SQL or second session store in the BFF. |
| S2 — [AuthController:65](../../../../apps/student/src/Auth/AuthController.php#L65), [IdentityRelay:37](../../../../apps/student/src/Auth/IdentityRelay.php#L37), [AuthResponses:14](../../../../apps/student/src/Auth/AuthResponses.php#L14) | Explicit route-selected exchange accepts no body/query scope. One audience-bound proof is kept with expiry and Identity-cookie hash. Current validates online, discards bad custody, and never silently exchanges. Cookie/CSRF go only to Identity; validate sends server/actor credentials without browser cookies. Fixed origins, no automatic retry, safe private/no-store responses. | Preserve exact expiry (`expires_at <= now` refuses), revoke and credential filtering. Proof authenticates a principal/session, not School, Content, session-object or handoff permission. Logout failure discards local custody but does not prove owner revocation. |
| S3 — [auth view:13](../../../../apps/student/resources/views/auth.blade.php#L13), [auth JS:63](../../../../apps/student/resources/js/auth.js#L63) | Auth controls only; the exchange button selects `community`. The page explicitly says chat and lesson are unavailable. | An authenticated screen is not a workspace. Ai use needs its own explicit auth phase; exchanging for `ai` currently replaces the one held proof. Simultaneous credential routing/custody is not implemented. |
| S4 — [AiSession:17](../../../../modules/ai/AiCore/src/Domain/Sessions/Models/AiSession.php#L17) | Existing `ai_sessions` binds learner, school, saved initiator, class/discipline/topic/module; holds learning context/revision, educational status and separate closure request/snapshot/claim/finalization fields. Platform/null-school rows are permitted storage. | Keep native EducationSession identity. Technical AssistantSession, conversation, Turn, Run, task, browser login and closure are different identities. Null school does not authorize private tutoring. |
| S5 — [LessonIntent:19](../../../../modules/ai/AiCore/src/Domain/Lessons/LessonIntent.php#L19), [AssistanceMode:8](../../../../modules/ai/AiCore/src/Domain/Lessons/AssistanceMode.php#L8), [LearningContext:16](../../../../modules/ai/AiCore/src/Domain/Lessons/LearningContext.php#L16) | Canonical goal/mode/checkpoint/next-step data and fixed pedagogy; exact shape and bounds below. `full_solution` and unknown modes refuse. | Reuse this declared context; it is neither instruction authority nor accepted observation/mastery. An older journey's conditional full-solution proposal is not an installed fifth mode. |
| S6 — [SessionLearningContext:38](../../../../modules/ai/AiCore/src/Application/Lessons/SessionLearningContext.php#L38), [authorize:80](../../../../modules/ai/AiCore/src/Application/Lessons/SessionLearningContext.php#L80), [migration:20](../../../../modules/ai/AiCore/database/migrations/2026_11_05_120000_add_session_learning_context.php#L20) | Local read/update requires school scope, online unscoped `ai` proof, actor=student=saved initiator, current student membership and school `personal_data` consent. Only binding metadata precedes authorization. Update locks/rechecks bindings, expiry, active/no-closure state and expected revision; current equal-value writes are no-ops. Native SQL guards shape/revision/association and used-schema rollback. | Reuse the completed self-study mechanism, not its fixtures as a session-start API. Read can return context from a terminal session; update cannot reopen it. Persistence failure is safely unavailable and requires a fresh read. |
| S7 — [StartSession:42](../../../../modules/ai/AiCore/src/Application/Interactive/StartSession.php#L42), [ResolveStartMode:23](../../../../modules/ai/AiCore/src/Application/Interactive/Media/ResolveStartMode.php#L23), [FSM:16](../../../../modules/ai/AiCore/src/Domain/Sessions/StateMachines/AiSessionMachine.php#L16), [SessionControl:10](../../../../modules/ai/AiCore/src/Domain/Sessions/SessionControl.php#L10) | Local start checks school/membership/base consent, topic or published module, and prepares a **realtime media** mode outside FSM locks; creation saves the trusted actor argument. It accepts no goal, expected revision or keyed start operation. FSM has start/end/abort/expire and no reopen. Saved-initiator comparison controls end/abort locally. | Do not expose caller `actor_id` as authentication. Four pedagogical modes are unrelated to media mode. Exact text-only start reuse/adaptation, first-context save and lost-response recovery need SC1/SC3, not a direct browser call to this class. |
| S8 — [Ai routes:8](../../../../modules/ai/AiCore/routes/internal.php#L8), [Ai operation catalog](../../../../contracts/ai/http/v1/operations.json) | Neither declares student EducationSession start/discovery/read/update/status. Existing `ai.runs.request/read/decide` have task semantics; a catalog draft/`implemented_in` label is not endpoint proof. | Missing native wire ingress is explicit. Do not rename task APIs or publish `/internal/*` through a generic BFF proxy. |
| S9 — [composition:450](../../../../modules/ai/AiCore/src/AiCoreServiceProvider.php#L450), [School reader:40](../../../../modules/ai/AiCore/src/Infrastructure/Clients/School/HttpSchoolMembershipReader.php#L40) | Configured Identity/School readers provide current facts. School uses `school.actor_context.resolve`, rejects malformed/foreign/duplicate rows; selectors confer no delegated authority. TopicResolution, SessionKnowledge and LibrarySegment retain unavailable defaults. | Auth success and a stored topic ID do not establish an authorized context-choice catalog or fresh material. Missing actual reader/config stays unavailable. Dated missing-Content claims in older design tables must be reconciled with S10. |
| S10 — [PrepareLesson:17](../../../../modules/ai/AiCore/src/Application/Lessons/PrepareLesson.php#L17), [Content reader:22](../../../../modules/ai/AiCore/src/Infrastructure/Clients/Content/HttpMaterialPassageReader.php#L22), [material statuses](../../../../modules/ai/AiCore/src/Contracts/MaterialPassageStatus.php) | Preparation is an actor-bound fresh Content read outside SQL and creates no session/Turn/runtime/provider/money. Reader validates exact entry/topic/section/revision/hash and audience, valid UTF-8 and at most **4096 bytes**; no positive cache/retry. Available/missing/unpublished/withdrawn/stale/denied/empty remain distinct. | Keep owner evidence and stricter passage bound; journey-wide text/code-point budgets do not enlarge this byte limit. No permitted passage means no fabricated grounded answer. Credential routing and actual context selectors still need SC2/SC4. |
| S11 — [CloseSession:31](../../../../modules/ai/AiCore/src/Application/Interactive/CloseSession.php#L31), [closure worker:29](../../../../modules/ai/AiCore/src/Application/Interactive/ProcessSessionClosure.php#L29), [finalizer:37](../../../../modules/ai/AiCore/src/Application/Interactive/FinalizeSessionClosure.php#L37) | Saved actor is checked even for repeated close. Terminal status and durable intent precede worker processing; public output is empty until finalized, then requires current attestation. Worker recovers the saved operation/body with claims and bounded failure/operator custody. Known published completion/current attestation precede once-only local effects. | Educational `ended` is not successful output, finalization or delivery. Preserve legacy financial/task custody; poll/reconcile cannot restart a provider or free unknown money. Counter-derived mastery in finalizer is not I12 source-bound accepted observation evidence. |
| S12 — [interactive erasure:59](../../../../modules/ai/AiCore/src/Application/Lifecycle/InteractiveErasureHandler.php#L59), [AiCore context](../../../../modules/ai/AiCore/CONTEXT.md) | Erasure clears learning text and advances its revision while retaining closure/task custody. Context records historical scoped qualifications and their explicit fixtures/exclusions. | Do not restore old drafts automatically after erasure/regrant. Local erasure is not cross-owner completion (OH8), and historical GREEN is not candidate runtime/browser evidence. |

## Proposed authority and identity contract

First admitted context remains **school self-study**, acting-as absent. No new staff,
guardian, other-child, private tutoring or report authority is inferred. AiCore is the
sole writer of session binding, declared learning context, educational status and closure.
Identity owns principal/session/consent; School owns enrollment and school context;
Content owns material visibility/revision; Messenger owns visible transcript. Runtime
and Commerce retain their execution and financial writers. Browser/BFF selection is intent.

Proposed protected-operation sequence, requiring the real ingress in SC1/SC2:

1. Separate explicit auth/exchange from start/read/update/status. Route selects the
   target audience; the BFF uses its server credential plus the correct opaque proof,
   never browser actor/role/grants, a generic destination or machine authority alone.
2. Authenticate current principal, resolve saved session metadata, and authorize exact
   actor/learner/school/object/action/purpose before private context or material read.
   Recheck current membership and required consent; a historical receipt is no grant.
   Discovery/status must also authorize; possessing an ID/cursor/key grants nothing.
3. Prepare current owner observations outside SQL. A short AiCore-local write rechecks
   binding, expiry, expected revision and closure fence; no HTTP/Files/Notifications/
   provider IO under a transaction/lock. Source/disclosure/effect checks recur where used.
4. Trace each browser route with ADR-007's maximum two sequential owner hops. Existing
   S6 preflight performs three sequential owner reads (Identity, School, Identity
   consent); it is explicitly not a qualified browser ingress. SC2 must supply a
   compliant current-authority route/custody design and evidence. Removing a check,
   hiding exchange or using positive authorization caches does not resolve this gap.
5. Revoke/expiry/outage blocks protected disclosure/new effects; outstanding accepted
   work retains its owner operation and financial reconciliation. A deferred continuation
   needs actual trusted-source custody/current-policy protocol, not an expired browser
   proof renewed using a service bearer. Local SQL promises no atomic distributed revoke.

Identity cookie stays with Identity relay; server/actor credentials never enter browser
JSON/storage, URL, transcript or logs. Responses remain private/no-store and safe on
errors. The current one-proof custody is preserved until SC2 adopts a change; no assumed
multi-audience credential cache. ParentLink consent, Teacher/Homeroom labels and roster
facts do not grant sensitive report or ordinary handoff disclosure authority.

Keep distinct identities and revisions in proposed responses:

| Value | Meaning / rule |
|---|---|
| Selected context | Exact learner, school, class/discipline/topic/module selectors plus a server-issued selection/binding revision. This revision is **proposed**, not S6's installed learning revision. Current owner facts validate choices; labels never authorize. |
| EducationSession | Existing AiCore ID and immutable saved associations; technical session, login and conversation refs are separately named and nullable until their owning receipt exists. No fabricated refs to fill the UI. |
| Learning context | Exact `version=1`, `goal`, `mode`, `checkpoint`, `next_step`, with separate `learning_context_revision`. Goal is trimmed UTF-8, 1–4000 Unicode code points; modes exactly `explain`, `guide`, `check`, `practice`. Each optional text is trimmed UTF-8, at most 4000 code points; empty becomes null. Full canonical object, no extra mastery/source/confidence fields. |
| Existing revision behavior | New row has null context/revision 0. Changed context increments once; equal data at current revision is a no-op; stale expected revision conflicts even for equal text. Null context with a later revision can reflect clearing/erasure and does not prove why it is absent. Never infer “no history” or restore an old draft from it. |
| Operation/receipt | Stable owner operation ID binds actor, school/learner/session or start context, purpose and canonical body digest. Same key/body returns saved status; changed body conflicts. This is **proposed start/status custody**, absent from S7; correlation ID/time/text hash alone cannot deduplicate. |
| Source evidence | Content identity/revision/hash/publication basis/audience separate from read `observed_at`; checkpoint is a user declaration. Neither observation time nor checkpoint revision is an accepted learning-observation revision or proof of mastery. |

## Proposed start and continuation surface

The journey's selected browser façade is reused as a proposal. Native AiCore operation
IDs, schemas, error mapping, capability admission and adapters must be adopted before
implementation (SC1–SC4). Every route below is **absent** in S1/S8. These responsibilities
are not permission to publish a new API or broaden this execution's write set.

| Proposed browser responsibility | Request / authorized response | Commit, failure and recovery obligation |
|---|---|---|
| `GET /student-api/v1/context` | Current permitted school/learner/topic choices and selection revision; explicit authorized-empty versus unavailable. No browser-supplied role or grants. | School/Content own facts. Empty timetable need not forbid a separately permitted topic; missing catalog cannot be synthesized from cached IDs (SC4). |
| `POST /student-api/v1/learning-sessions` | Stable start key, exact selection revision, goal and assistance mode; server resolves actor/self learner. Return real session ref and acknowledged context revision or a recoverable pending operation ref. | SC3 chooses how native create and initial context save compose. S7 creates context=null and S6 cannot insert context with creation. If initialization is staged, expose pending initialization and recover the **same** session; never advertise goal saved or create another session after a lost reply. |
| Discovery for continuation — route unresolved | Actor-authorized minimal session summaries, topic/context and status with opaque pagination/cursor and selection binding. | AiCore must choose a list/discovery API or approved stable-ref recovery mechanism (SC1). A successful empty authorized page is not source-history completeness. No raw Ai tables, person aggregate or cross-school search in BFF. |
| `GET /student-api/v1/learning-sessions/{id}` | Saved goal/mode/checkpoint/next step/revision, immutable bindings and distinct educational, initialization and closure states; real optional conversation/runtime refs only. | Reauthorize on refresh/reconnect and context change. GET creates no session/run/message and does not reopen. Missing/denied object yields no private metadata; exact nonenumerating wire behavior belongs to SC1. |
| Learning-context update — route/method unresolved | Exact session/selection binding, nonnegative expected learning revision and full canonical S5 object; authorized reply has committed revision/value. | Reuse S6 compare-and-set semantics. Conflict reads current value and lets user reconcile; no blind overwrite/merge. Unknown save reads current revision/status before deciding any retry. It does not submit a message, start a model or accept mastery. SC1/SC3 must adopt wire mapping. |
| Start/update/closure status and reconcile — routes unresolved | Stable operation or session ref, current caller authority; safe status/reason and owner retry guidance, distinct from saved text. | Receipt/status protocol must resolve lost commit acknowledgment without a second start/effect. Unanswered status is unknown/unavailable, never proof no session exists. A safe metadata receipt cannot disclose private context without current authority. |

Start and first goal save need an explicit owner protocol, not a transaction spanning
School/Identity/Content or BFF compensation. Ui may show ready only after the owning
read confirms the intended binding and saved context. It must retain an acknowledged
operation ref across authorized refresh according to SC3/SC7; sensitive goal/checkpoint
must not be persisted to localStorage, telemetry or a new server draft store by default.
Retry retention/expiry and abandoned initialization cleanup need owner policy, not an
invented duration or deletion of a session with unresolved closure/money.

For an **active session without closure**, continuation means read the same owning ID,
present its saved next step/checkpoint as declared text, and edit under its current
revision. Independent topic sessions keep separate drafts/revisions/history/credentials;
same goal text never merges them. Generation failure does not itself close or restart it.

For **ended/aborted/expired or closure-in-flight** sessions, current authorized context
read is possible in S6; updates are prohibited. Proposed safe UI is a read-only prior
context with distinct closure/status information. Whether a deliberate “continue topic”
creates a successor and copies any permitted declarations is an **unresolved AiCore
educational/lifecycle decision SC5**. No auto-reopen, clone, copy of erased data, or new
session on refresh is allowed. Do not label `ended` as delivered/completed model output:
S11's empty close return means no finalized output, not success or zero learning result.

Message/history/input cancellation routes remain the journey's separate N1.2/N2.2
contracts, not added by this prerequisite. Read a prior input/status before reconnect
resend; keep the same message key if replay is permitted. EducationSession continuation
does not itself produce a Turn, Invocation, response or cost. For future paid output,
known published result, current disclosure authority and confirmed capture precede
text; durable reply receipt precedes client `completed`. Generated, persisted, displayed,
read, heard and human accepted remain different facts. No early token streaming is admitted.

## Proposed UI states and available recovery

Render auth, context, save/operation and closure status separately; one `authenticated`
or `active` flag cannot imply the whole workspace is ready. Use the selected school's
and topic's explicit labels, keyboard controls, visible focus, labeled inputs and an
announced status region. Preserve an in-memory draft through recoverable UI errors while
its authorized context remains current; clear/hide private render/draft on logout,
identity/learner/school change, revoke or erasure and fence late replies from old context.
Draft reload after auth requires SC7, not implicit sensitive persistence.

| State / source | Proposed presentation and next action | Forbidden inference / side effect |
|---|---|---|
| Checking/authenticated/expired/denied/unavailable — existing auth | Reuse S2/S3 auth behavior; expired asks login, denied gives safe explanation, unavailable offers explicit check/retry. Separate explicit Ai exchange when required. | Authenticated is no school/object grant. No exchange loop, anonymous fallback, machine refresh or claim that failed logout revoked Identity. |
| Context loading / authorized empty / context unavailable | Show choices only from current owners. Authorized empty names no available choices; outage says selection cannot be checked and offers retry. | No fake topic/material, guessed school or manufactured empty-history success. Existing page has no such adapter yet. |
| Start pending / initialization incomplete | “Preparing your session”; retain safe owner operation/status ref, disable duplicate start, inspect status. | No ready/saved-success claim from a click, timeout, admission-only response or orphan ref. |
| Start/save unknown | “Checking whether it was saved”; read owner status/current context after reauth as needed. Keep key/body unchanged. | Do not turn unknown into failure, create a new start or silently resend a changed draft under the old key. |
| Ready / saving / saved | Show authorized saved context and its revision, distinguish unsaved draft, confirm saved only from owner receipt/read. No AI is needed for declaration edit. | UI/model suggestion is not accepted observation, mastery or an official mark. |
| Stale selection or learning revision / closed | Explain context changed; load current state, offer deliberate reconciliation when still writable. Terminal/closing context stays read-only pending SC5. | No last-write-wins, auto-merge, reopen or transplant to a different session. |
| Material missing/unpublished/withdrawn/stale/denied/empty | Preserve exact owner status internally; show only permitted safe reason and next selection/recheck action. Unavailable transport remains separate. | No fabricated citation, whole-book fallback or exposing restricted material/existence. Fresh permitted evidence is required before grounded use. |
| AI disabled / entitlement denied / provider unavailable | Explain which activity is unavailable; keep permitted context read/edit and independent help affordance where actual protocols allow. Known safe pre-admission refusal can be shown failed. | No invented answer, zero/known usage from unknown, automatic provider retry, new reserve or implicit media fallback. Session read/edit is not billable model work. |
| Closure pending/queued/operator-needed/finalized | Show owner-derived safe state and status/recovery route; only authorized published output is viewable. User may inspect current status; operator custody stays with owner. | Terminal status is not financial finality, delivery or mastery. Browser cannot drive console workers, repeat capture/provider or delete unresolved work. |
| Human help requested / unavailable / pending / receiver-persisted / acknowledged | Use I12's minimum permitted summary and exact receiving protocol only after relevant OH inputs. Missing route gives truthful unavailability; receipt and human acceptance labels remain separate. | Button/click/enqueue does not mean “teacher informed”. No transcript transfer, guessed recipient, new consent-free ordinary handoff or claim that current BFF exposes crisis intake. |

The journey proposes 401 login, 403 denial, 409 conflict, 422 invalid input and 503
dependency unavailable; these are **not installed session HTTP mappings**. SC1 must
adopt actual schemas/statuses. Safe state and next action must survive malformed,
pending, unknown and lost transport replies without exposing owner exceptions/SQL/text.
Polling/backoff follows bounded owner guidance; no automatic mutation retry. Independent
crisis floor must remain available through its actual authorized path without generation;
ordinary educational handoff is not that crisis protocol (OH6/OH7).

## Missing owner inputs and approvals

These are implementation gates and required evidence, not newly granted policies. Their
absence is the intended output of this design prerequisite; implementing the affected
behavior must stop at the relevant gate. No new approval is required merely to write
this document. No actual approved input is claimed here.

| Input | Responsible owner / exact missing artifact | Evidence and dependent behavior kept closed |
|---|---|---|
| **SC1 — native student session API** | AiCore contract owner: authenticated start, authorized discovery/ref recovery/read, context update and operation/closure status/reconcile; canonical operations/schemas, current object authorization, error/nonenumeration semantics and capability admission. | Actual catalog/routes/handlers/consumer bindings and allowed/denied/revoke/outage receipts. S8 has none. BFF workspace integration cannot use local classes as a wire API. |
| **SC2 — browser ingress and credential custody** | Identity/School/AiCore and student boundary owners: route-specific audience/service grants, current self/object/consent checks and deferred custody; exact compliant call graph, expiry/revoke/race behavior and single-proof versus adopted alternative custody. Content/Community join for their own routes. | Trace every auth, start, read, update and status path including dependent reads within ADR-007, not just first hop. S6 three-read preflight and S2 one-proof auth do not establish it. No missing check may be dropped for hop budget. |
| **SC3 — text start, initialization and idempotency** | AiCore session/pedagogy owners: explicit keep/adapt decision for S7 realtime start versus text-only entry, required declarations/context, stable start operation/body/replay and status custody, partial-init recovery/abandonment and no provider/billing side effect on declaration operations. | Source-bound negative/lost-reply/competing-start/partial-save proof; actual receipt retention/retry policy. S7 has no keyed start or goal; S6 SQL inserts context=null. Do not call audio/media preparation a text start approval. |
| **SC4 — permitted context and material selection** | School/Content with AiCore and student consumer: actor-bound school/class/topic/module choices, revision/freshness/empty semantics, bindings, exact material credential/purpose routing and withdrawal behavior. | Real owner adapters/current checks and consumer traces. Membership facts and installed passage reader are reusable subsets; unavailable topic/default readers and absent BFF selector cannot be replaced by a static positive catalog. |
| **SC5 — terminal continuation semantics** | AiCore educational and lifecycle owners: active versus ended/aborted/expired behavior, whether a deliberate successor is allowed, copied fields/provenance, erasure/revoke/closure fencing and compatibility with unresolved money. | Approved decision plus native state/recovery tests. Existing FSM has no reopen; authorized terminal read does not permit terminal edit or automatic successor creation. |
| **SC6 — I12 dependencies** | I12's appointed AiCore/educational/source/authority/privacy/safety/receiving/runtime owners; exact relevant OH decisions listed below. | Accepted I12 **prerequisite design** is reused; I12 implementation is still open. Observation/projection/handoff/lifecycle UI cannot claim success without its actual owning protocol, policy and receipts. |
| **SC7 — UI draft and operation-reference lifecycle** | Student boundary with Identity/AiCore/privacy/lifecycle owners: approved minimal refresh recovery refs, sensitivity/retention/erasure and account/context switch rules; any durable draft proposal requires explicit policy and owner. | No new sensitive browser/server persistence by default. Refs remain authenticated selectors, not grants; reconcile after reauth cannot resurrect erased learning text. Existing local auth session custody does not approve lesson draft storage. |
| **SC8 — implementation and qualification admission** | Coordinator with AiCore/student/integration/deployment owners: accepted relevant SC/OH inputs, authorized code/tests/catalog scope, active ledger entries before discovery, actual owner routes and affected consumers. Independent review/check receipts; later C3/N2.3 and separately authorized N2.4 rollout. | Candidate-bound PG16/recovery/owner-boundary evidence, separately browser accessibility/E2E and deployment/provider evidence where claimed. This design, proposed selectors and V1 do not supply them. |

I12's exact OH IDs remain open; this document neither approves nor renumbers them:

| I12 gap | Owner / required input retained for I26 |
|---|---|
| **OH1** | AiCore educational/pedagogy/safety: observation decision-maker or approved automated rule, evidence sufficiency, claim/confidence/sensitivity and accept/reject authority. Checkpoints do not fill it. |
| **OH2** | Community/Messenger, Content, AiCore and runtime derivatives: trusted current source/revision/visibility/change/tombstone/freshness and replay/ACK protocol. Browser refs and clocks do not fill it. |
| **OH3** | AiCore, Identity/School and appointed private-tutoring policy owner: current actor/object/context/purpose/recipient matrix and deferred authority. School self-study is the existing narrow example; staff/guardian/private contexts stay unavailable without this input. |
| **OH4** | Privacy/lifecycle, AiCore educational/safety, Identity/source/recipient owners: approved processing/consent/subject-map/classification, allowed payload/provider/region, retention and erasure/hold policy. Existing `personal_data` context consent is not blanket observation or disclosure approval. |
| **OH5** | AiCore knowledge/session owners: explicit legacy counter/KnowledgeRunDelta/aggregate keep/adapt/migrate decision, attribution/dedup/rebuild and rollout/rollback. Do not reinterpret closure ratios as source-bound mastery or disclose unqualified person totals. |
| **OH6** | AiCore handoff and Identity/School plus an explicitly appointed receiving owner: recipient authority, minimum payload/confirmation, idempotent request/status/receipt/withdrawal and human acknowledgment semantics. Notifications is not appointed by assumption. |
| **OH7** | Safety, Moderation, AiCore, Identity/School and Notifications: actual crisis P1 student binding, P2 deferred-principal/production authority and P3 origin-to-inbox receipts; private-context safety policy separately. Preserve the native crisis floor without claiming unresolved origin/browser qualification. |
| **OH8** | Source/AiCore/runtime/index/cache/recipient lifecycle and Platform privacy/hold owners: derivative inventory, invalidation/erasure/status/hold-release protocol, deadlines/operator custody and per-owner completion receipts, including restore/regrant anti-resurrection. Local cleared context proves no remote completion. |
| **OH9** | Coordinator/integration/deployment owners: relevant approved inputs, implementation admission and actual boundary/recovery qualification, separately production/rollout approval. I12 design acceptance is not its implementation or this approval. |

## Executable dependent scenarios — specifications, not executed tests

Affected scenarios/consumers are selected **before future test discovery**: student BFF
presentation/transport, AiCore session/learning-context/closure, Identity principal/consent,
School context/membership and Content current material. Community/message/runtime,
Commerce, observation/handoff receivers and lifecycle owners become affected when their
actual path changes; do not replay unchanged GREEN as proof of this document.

Future `StudentWorkspaceTest` and `StudentContinuationTest` are the brief's proposed
selectors; neither test file was found in the inspected student/AiCore test trees.
The implementation owner creates meaningful tests inside a later authorized write set,
registers them in the active ledger **before discovery**, and assigns actual module and
service contours. No-tests is failure. Synthetic positive policy/source/capability rows
must be explicit; they qualify neither production principal nor owner approval.

Fixture notation: student **S**, unrelated learner **T**, school **A** and unrelated school
**B**, independent topic sessions **EA/EA2**, declared context **C@r1**, start operation
**K** and changed body **D2**. Positive authority is synthetic unless actual owner-approved
inputs and entrypoints are supplied. Cases lacking genuine mandatory inputs exercise
unavailable; do not add a permissive mock to manufacture admission.

| ID / owning boundary | Setup and action | Required observable negative/recovery oracle |
|---|---|---|
| **W1 / student → Identity → AiCore** separate authentication | Login S, explicitly exchange for Ai, select permitted A/topic; start K with canonical goal/mode. Then pass only service bearer, forged actor/role/acting-as or Community proof to the protected route. | Genuine admitted path returns the one owning session/initialization receipt; invalid variants cause no session/context read/write/model/money. Count actual hops including authorization reads; absent SC1/SC2 returns unavailable. Reauth with proper audience then reconcile K, never mint authority from old refs. |
| **W2 / student + AiCore** lost start acknowledgment | Drop reply after native start commit, refresh/reconnect and resubmit same K/body; race two identical requests. Separately replay K with D2 or another learner/school binding. | Exactly one session and initialization operation, same saved refs/revision; mismatch conflicts or denies without second session/disclosure. Status outage stays unknown and does not permit a new key. Recover with authenticated owner status; source S7 alone cannot satisfy this case. |
| **W3 / AiCore** partial initialization | Commit creation with null context, crash before goal save or before save ACK. Retry recovery K, then fail local persistence. | Pending initialization remains distinguishable from ready/saved. Same session is completed exactly once or retained for approved operator/abandon policy; no orphan success, second start, hidden model/billing or deletion of unresolved custody. Locked write and receipt are atomic per adopted SC3. |
| **W4 / AiCore** context validation | Submit blank/malformed UTF-8/4001-code-point goal or optional text, unknown/`full_solution` mode, added mastery/confidence fields; test exactly 4000 emoji and whitespace optional fields. Inject instructions/role grants into goal. | Invalid variants leave context/revision/effects unchanged; canonical bounds/normalization match S5. Valid goal remains user data, optional blank becomes null and no instruction/grant/mastery changes. Browser byte/UTF-16 counts cannot substitute for owner Unicode validation. |
| **W5 / AiCore** simultaneous edits and unknown save | Two tabs read r1; one saves C2, another saves stale r1 (including identical desired text). Lose successful save reply; reread current before retry. | One revision advancement; stale request conflicts, no overwrite. Equal data at current revision is no-op, unchanged revision. Unknown response never silently overwrites later edit; show acknowledged state and explicit reconciliation. No provider/task/reserve/message effects. |
| **W6 / Identity/School + AiCore** revoke/expiry/outage | Warm read/update; separately revoke session, membership and required consent, reach exact proof expiry, or make each current owner unavailable. Inspect query/IO order and response/log private markers. | Refuse before private text/model/disclosure, preserve row/custody, distinguish denied/expired/unavailable. Binding-only metadata may precede authorization; no positive cache or private SQL/error leakage. Fresh reauth/regrant permits current read only when still valid; erasure is not undone. |
| **C1 / student + AiCore** refresh without execution | Save goal/checkpoint/next step on active EA, close browser, reauthenticate and discover/read EA; make provider unavailable and then refresh repeatedly. | Same session and saved revision/text appear only under current authority; no new session/Turn/Invocation/message/cost. Status outage offers retry instead of fake completed response. Authorized empty discovery is distinct from unavailable and historical completeness. |
| **C2 / student + owners** topic/school/learner isolation | Seed EA/EA2, unrelated B and T, terminal session and null-school legacy row. Switch selection while an old read/save reply is delayed; directly request foreign IDs/cursors/K. | Independent topic context/revisions preserved; no cross-context goal/history/material/credential/totals. Late replies cannot paint the new workspace or apply old drafts. Foreign and private/staff/guardian requests refuse without private existence/text; no automatic person merge or actor change. |
| **C3 / AiCore** close/update race and terminal continuation | Authorize edit then commit close while editor waits on lock. Read ended/aborted/expired and attempt update, reopen or automatic refresh successor. | Close wins; unchanged context revision, durable closure retained, edit refuses. Authorized terminal read stays read-only; no implicit reopen/new session/copy. After SC5 adopts deliberate successor, test only its approved fields and fresh authority with original unresolved closure untouched. |
| **C4 / School/Content → AiCore → student** current context/material | Empty timetable with separately permitted topic; separately withdraw/change revision/hide section, corrupt passage hash/audience or exceed 4096 bytes after warming preparation. Advance observation time alone without changing content. | Empty schedule is not invented permission/denial. Exact owner states survive, no forbidden/teacher-only text or fake citation; stricter byte bound enforced. Outage is not authorized empty. Restore fresh permitted exact selection/evidence through owners; do not relabel timestamps as revisions or reuse old disclosure grants. |
| **C5 / AiCore + runtime/Commerce** closure and unknown output | Close EA, drop admission/finalization ACK, make provider/payment outcome uncertain and revoke disclosure consent after capture; request status/output twice. | Stable operation/body/task/capture custody; no provider replay/recapture/release, no output while unfinalized/unauthorized. Later known output/current authorization permits once-only local completion through owner recovery. `ended`, empty close result and unknown usage do not become completed delivery/mastery/zero cost. |
| **C6 / student + AiCore/lifecycle** erasure and stale drafts | Save C@r1, erase via actual owner lifecycle; reconnect a pre-erasure tab, replay r1 and regrant consent. Delay remote cache/handoff erasure receipt; include lawful hold. | Learning text cleared and revision advanced; old write conflicts, no autosave resurrection from draft/cache/regrant. Preserve closure/task/money and approved hold restrictions; remote completion remains pending until required OH8 receipts. Local null context alone supplies no erasure reason or cross-owner claim. |
| **C7 / student transport** safe degradation and custody | Disabled surface, malformed/pending/unknown/redirect/timeout replies, invalid CSRF and foreign headers; logout loses reply; alternate Ai/Community exchange. | Safe no-store states, no private/credential exception leak, fixed allowlisted routes and no automatic retry/refresh. Local proof discarded on failure; owner revoke not claimed without ACK. Current one-proof behavior remains explicit, and failed auth creates no workspace authority. |
| **C8 / I12 + receiving/safety owners** help without AI | Disable generation, no approved ordinary receiver, forged Teacher/ParentLink recipient; after relevant OH approval, send permitted minimum twice and lose receiving ACK. Separately exercise actual authorized crisis path. | Ordinary unavailable remains honest; no guessed recipient/private transcript. Approved path uses one operation/payload and real receiving status; persisted differs from human acknowledged/accepted. EducationSession need not close or produce observations/AI. Preserve independent crisis floor, without claiming unresolved OH7 origin/private/browser authority. |
| **C9 / student browser** accessible reconnect and status | Keyboard-only start/save/retry/context switch with actual owner test endpoints; disconnect after admission, reconnect, expire login and deliver delayed replies. | Visible labels/focus, announced pending/unknown/conflict/denial and meaningful next action; no draft silently submitted/lost across permitted transient failure, no protected content after revoke/account switch. Reconnect reads same operation first; no duplicate mutation. Scripted HTTP fixtures alone cannot pass browser/accessibility qualification. |
| **C10 / AiCore boundary** transaction and rollback order | Enter start/update from an enclosing SQL transaction; fail local save/event/receipt write and sensitive audit where required. Capture all owner/provider calls and native rows. | Refuse caller transaction before owner IO; rollback leaves no partial local mutation/receipt. No remote IO inside locks, no private bindings in errors. Recover known committed work through same operation; failed response is not unconditional write permission. |

Use guarded run-owned PostgreSQL16 for SQL/tenant/revision/concurrency/transaction and
recovery claims, and actual owner/consumer HTTP bindings for authority claims. AiCore's
future application/integration selectors may be `StudentWorkspaceTest|StudentContinuationTest`
only once real tests/contours exist. These are **future commands**, not executed proof:

```bash
# Future implementation only: supply owner inputs, create/register tests before discovery.
tools/bin/suite ai AiCore application --filter='StudentWorkspaceTest|StudentContinuationTest'
tools/bin/suite ai AiCore integration --filter='StudentWorkspaceTest|StudentContinuationTest'
```

Multiple tuples run sequentially through `tools/bin/suite --batch`.
Student service boot/component selection uses its actual service runner; it does not
honor a module `--filter`. No whole service/suite, full/image/release/model or browser
campaign is launched by this design. Register new tests before discovery in a later
authorized implementation; this doc-only change creates no executable invariant/checker.

### Existing assertions inspected, not executed here

| Test source | Reusable coverage and limit |
|---|---|
| [LearningContextTest](../../../../modules/ai/AiCore/tests/Unit/LearningContextTest.php), [LessonIntentTest](../../../../modules/ai/AiCore/tests/Unit/LessonIntentTest.php) | Shape, normalization, Unicode bounds, mode rejection and goal/instruction separation. No browser, principal or model qualification. |
| [SessionLearningContextHostTest](../../../../modules/ai/AiCore/tests/Feature/Boundary/SessionLearningContextHostTest.php) | Actual Identity/School HTTP + native Ai revision/read/update, foreign bindings, revoke/regrant/expiry, closure race, safe persistence failure and erasure. Existing session/enrollment/family/capability prerequisites are explicit fixtures; test calls local action, not a student session wire ingress. |
| [SessionLearningContextMigrationTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/SessionLearningContextMigrationTest.php) | Runtime SQL shape/revision/binding guards and used/erased-schema rollback. SQL fixtures do not prove positive actor/consent authority. |
| [StartSessionObservationTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/StartSessionObservationTest.php) | Current observation ordering before FSM, transaction refusal, rollback/direct-start negative with explicit Content/School/media/consent doubles. No authenticated text start, idempotent discovery or browser proof. |
| [SessionClosureIntentTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/SessionClosureIntentTest.php), [SessionClosureWorkerTest](../../../../modules/ai/AiCore/tests/Feature/Interactive/SessionClosureWorkerTest.php) | Saved actor, once-only intent, expiry, lost admission/finalization ACK, captured/regrant/rollback/unknown and stale-claim recovery. Foreign Content/Commerce/provider facts are explicit doubles, not live production authority. |
| [StudentAuthHostTest](../../../../apps/student/tests/Component/StudentAuthHostTest.php) | Actual student HTTP/Identity fixture auth call graph, CSRF/rotation/allowlists, revoke/outage and exact expiry. Logical HTTPS cookie origin terminates at explicit loopback transport; not Chromium/production TLS or workspace. |
| [StudentAuthTransportTest](../../../../apps/student/tests/Component/StudentAuthTransportTest.php) | Explicit fault fixtures for pending/unknown/malformed replies, custody discard, credential filtering, disabled surface and safe errors. Fault-fixture evidence is distinct from actual owner acceptance. |

## V2 manual reconciliation record

For this candidate, V2 observes S1–S12 against installed owner source and the accepted
I12 prerequisite; the authority/identity, proposed surface and UI tables separate actual
behavior from proposals. SC1–SC8 identify missing session owners/inputs and all OH1–OH9
remain explicit. W1–W6/C1–C10 give setup, action, negative side-effect assertions and
recovery oracles, including unknown start/save, revoke, closure and erasure.
This is a **document-level observation**, not execution of those dependent scenarios.

Documentation verification is limited to this candidate's structure, relative link
targets/source line anchors and whitespace; its SHA-256 is emitted by the local check.
No application behavior changes, no new tests/ledger registration, no generation/setup
step, no unchanged runtime GREEN replay, no browser/provider call or production approval.
V1's command is withheld and belongs to the conductor; no V1 exit is claimed here.
Review/check receipts and final digest binding remain coordinator-owned.

Completion means this proposed prerequisite is source-grounded and reviewable with its
exact gaps. It does not mean SC/OH inputs are approved, native student start/continuation
is implemented, ordinary help delivered or parent N1.6/N2.2/L.2/N2.3/TARGET/HYBRID closed.
