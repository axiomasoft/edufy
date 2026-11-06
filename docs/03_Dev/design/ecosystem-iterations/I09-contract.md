# I09 prerequisite — Lesson Pack, timetable and assignment source binding

Date: 2026-11-06. Evidence level: **design and static owner-source reconciliation**.
Observed repository base: `23f23c4b79b92bc95262716c1a81d657c0231c42`.
This is the bounded prerequisite for `lesson_pack_timetable_assignment_contract`,
under existing N1.4/N2.1. It implements no binding, approves no policy or educational
content, and qualifies no model, production source, deployment or user journey.
Logical fields, outcomes and steps below are proposals for owner adoption, not
registered operations, wire schemas, database columns or existing PHP interfaces.

## Scope and adopted boundaries

The selected execution-input authorizes this file only. The read-only
[I09 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I09.md)
describes dependent implementation and names `I09.md` for design; this input's narrower
design scope and explicit `I09-contract.md` destination govern this delivery.
No alternate document, application code, tests, registry or plan state is written.
The coordinator owns acceptance, mandatory independent review, registration and commits.

The following adopted inputs constrain this proposal:

- [Remaining work](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md)
  and [delivery packets N1.4/N2.1](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md)
  separate completed preparation/current Content reads from unfinished Lesson Pack,
  timetable, profile and model journeys. Their parent DoD remains unchanged.
- [State/identity/recovery contracts](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md)
  retain one writer per owner fact, trusted admission before sensitive IO and disclosure,
  immutable source pins subordinate to current permission, and stable recovery custody.
- [Text teacher journey](../22_TEXT_TEACHER_JOURNEY.md) permits independently authorized
  learning outside the timetable. Its conditional complete-solution wording remains
  unresolved against the stricter current implementation; it is not an exception grant.
- [I10 reconciliation](I10.md) leaves actual curriculum/Lesson Pack producers and their
  read/status/correction/revoke protocol at RP3, complete-solution policy at RP4, and
  authority/data/release qualification at RP1/RP5–RP7. This document does not close them.
- [AiCore](../../../../modules/ai/AiCore/CONTEXT.md),
  [Timetable](../../../../modules/school/Timetable/CONTEXT.md) and
  [ContentStudio](../../../../modules/content/ContentStudio/CONTEXT.md) establish owning
  boundaries; source methods below resolve the incomplete passport descriptions.
  [Test Strategy](../../Test_Strategy.md) requires structural/reference checks for
  this documentation change, without rerunning unchanged runtime suites.

## Actual sources, current authority and limits

These are inspected code facts, not new approval decisions or test results.

| Fact / owner | Actual definition and consumer seam | Status, authority and revision actually available |
|---|---|---|
| User intent and preparation — AiCore | [LessonIntent.instructions](../../../../modules/ai/AiCore/src/Domain/Lessons/LessonIntent.php), [PrepareLesson.execute](../../../../modules/ai/AiCore/src/Application/Lessons/PrepareLesson.php) | Goal is nonblank UTF-8, at most 4000 code points; explain/guide/check/practice retain the mandatory Socratic directive. Preparation makes a fresh actor-bound passage read outside any SQL transaction and returns intent/material. It writes no session, Run, provider or financial state and selects no Lesson Pack, teaching or assignment. |
| Saved learning context — AiCore | [SessionLearningContext.read/update](../../../../modules/ai/AiCore/src/Application/Lessons/SessionLearningContext.php), [AiSession](../../../../modules/ai/AiCore/src/Domain/Sessions/Models/AiSession.php) | Current audience-ai Identity proof, actor=student=saved initiator, current school membership and school personal_data consent are required. Binding refs remain fixed; update requires an active session, no closure and exact learning_context_revision. Same-value current updates are no-ops; persistence uncertainty requires a fresh authorized read. That revision is learner state, not any source owner's revision. |
| Teaching identity — SchoolOrg | [ClassSubject saving guard](../../../../modules/school/SchoolOrg/src/Domain/Models/ClassSubject.php), [JournalSubjectReader](../../../../modules/school/SchoolOrg/src/Infrastructure/JournalSubjectReader.php) | Teaching binds school, discipline, teacher and exactly one same-school class/group audience. Local Contracts supply teaching, dated group membership and applicable terms. Group intervals use joined_at inclusive / left_at exclusive. These facts grant neither AI source access nor report authority. |
| Calendar/audience applicability — SchoolOrg | [ScheduleSourceReader](../../../../modules/school/SchoolOrg/src/Infrastructure/ScheduleSourceReader.php) | Supplies schedule audience, calendar exceptions, rooms and term-relative parity inputs. Missing/ambiguous applicable term refuses; a cross-class stream without a grade cannot silently borrow a class's term. No approved curriculum/topic/Lesson Pack mapping is provided. |
| Effective schedule — Timetable | [LessonWindowReader contract](../../../../modules/school/Timetable/src/Contracts/LessonWindowReader.php), [implementation](../../../../modules/school/Timetable/src/Infrastructure/LessonWindowReader.php), [result](../../../../modules/school/Timetable/src/Contracts/LessonWindowReadResult.php), [window](../../../../modules/school/Timetable/src/Contracts/LessonWindowData.php) | Matching school context and a valid interval are required. effectiveForInterval applies school timezone/parity and returns complete/windows/reason; incomplete timezone/schedule/period time differs from complete empty. Windows carry teaching/date/period/class/group/status/times, but no student principal, source revision, freshness fence or approved AI purpose. periodWindows supplies time conversion, with null teaching/audience; it does not establish lesson applicability. |
| Schedule changes/materialization — Timetable, session writes — Journal | [BuildSessionCandidates.forDate](../../../../modules/school/Timetable/src/Application/Materialization/BuildSessionCandidates.php), [MaterializeSchedule.execute](../../../../modules/school/Timetable/src/Application/Materialization/MaterializeSchedule.php), [SynchronizeSessions.synchronize](../../../../modules/school/Journal/src/Application/Sessions/SynchronizeSessions.php) | Calendar, validity, parity, moves, additions, substitutions and cancellations produce planned/cancelled candidates. School/day locks serialize owner-local materialization through Journal's writer. Existing held/cancelled rows are preserved; only obsolete planned rows are removed. Replay behavior is not an AI read/status/revision protocol or historical completeness proof. |
| Conducted lesson — Journal | [ConductLesson](../../../../modules/school/Journal/src/Application/Lesson/ConductLesson.php), [StudentLessonReader.forInterval](../../../../modules/school/Journal/src/Infrastructure/StudentLessonReader.php), [Journal context](../../../../modules/school/Journal/CONTEXT.md) | Journal owns planned→held, amendments/cancellation and responsible-teacher checks. StudentLessonReader reconciles effective windows with retained held/cancelled sessions and dated enrollment; complete, unavailable and not_applicable differ. It is an existing local consumer seam, not a current student-authorized AiCore source endpoint. Schedule presence never proves a lesson was conducted. |
| Assignment issuance/content — Journal | [IssueAssignment.issue](../../../../modules/school/Journal/src/Application/Homework/IssueAssignment.php), [AssignmentWriter](../../../../modules/school/Journal/src/Contracts/AssignmentWriter.php), [Assignment model](../../../../modules/school/Journal/src/Domain/Models/Assignment.php), [initial table](../../../../modules/school/Journal/database/migrations/2026_09_13_040102_create_lsn_assignments_table.php) | Issuance authorizes the actor, teaching/discipline, exactly one class/group/student audience and a unique applicable term, then creates submissions and HomeworkIssued transactionally. The writer exposes issue only. source is a string; class_session_id/topics are optional. The inspected model declares no assignment lifecycle status or content revision; created_at and submission states cannot substitute. Current student-authorized content/status/correction/withdrawal and lost-reply read contracts remain missing. |
| Journal write authority | [JournalPolicy.write](../../../../modules/school/Journal/src/Policies/JournalPolicy.php) | Current school facts plus responsible teacher or school admin/director govern these writes. They do not authorize a student Lesson Pack read, pedagogical release, full-solution exception, report or mark generated by AI. |
| Bounded material — ContentStudio | [KbPassageHandler.read](../../../../modules/content/ContentStudio/src/Presentation/Internal/KbPassageHandler.php), [HumanAudience.student](../../../../modules/content/ContentStudio/src/Application/ChatTranscript/HumanAudience.php), [ReadKbPassage.read](../../../../modules/content/ContentStudio/src/Application/Knowledge/ReadKbPassage.php), [KbReadAuthority](../../../../modules/content/ContentStudio/src/Application/Knowledge/KbReadAuthority.php) | Existing current authorized passage protocol, detailed below. Publication custody must match exact entry bytes/revision; withdrawn/unbound legacy publication cannot supply text. Legal clearance, age and student-safe section selection remain owner checks. This proves neither curriculum mapping nor blanket model-processing rights. |
| Topic association — ContentStudio | [KbTopic](../../../../modules/content/ContentStudio/src/Domain/Knowledge/Models/KbTopic.php) | Optional discipline_id is an association, not a school-approved mapping between teaching, curriculum, assignment and Lesson Pack. Matching UUIDs, titles or text do not supply the missing decision. |
| Available remote school surface | [School operations](../../../../contracts/school/http/v1/operations.json) | Inspected active operations include context/enrollment/structure, not a Lesson Pack or assignment-source read/status operation. Catalog draft metadata and compatibility history do not establish a live endpoint. Local readers cannot be called across services by PHP import or SQL. |

The [schedule table](../../../../modules/school/Timetable/database/migrations/2026_09_13_030060_create_sch_timetable_entries_table.php)
has timestamps and applicability dates, not an exported revision protocol. There is a specific
unresolved endpoint discrepancy: candidate selection retains an entry on valid_to itself
(`valid_to < date` is excluded), while the overlap constraint uses
`daterange(valid_from, valid_to, '[)')`. I09 must not select inclusive versus exclusive policy
on its own. Timetable's owner must settle intended applicability and boundary tests (SB3).
This source observation is not a reproduced runtime failure; no migration is proposed here.

## Existing material protocol to reuse exactly

[Content protocol documentation](../../../../contracts/README.md#student-material-passage),
[request schema](../../../../contracts/content/http/v1/passages.read.request.schema.json)
and [response schema](../../../../contracts/content/http/v1/passages.read.response.schema.json)
define `content.passages.read`, `POST /internal/v1/passages/read`:

- Scope is school/content/<school-id>/passages.read. Payload binds actor, learner,
  class, topic, entry, section_index, requested_revision and purpose `lesson.read`.
  Authenticated caller is ai; actor must equal learner. Service grants and a current
  unscoped audience-ai Identity credential are distinct requirements.
- Content checks canonical active identity/age, enrollment, active school/class and
  KB inheritance. Audience is observed twice; changed observations refuse. External
  IO finishes before final owner-local repeatable-read/read-only selection.
- Only available supplies a version-1 student_safe section: nonblank valid UTF-8,
  at most 4096 **bytes** in owner/client enforcement. The JSON Schema string bound
  alone is not the byte check. Teacher-only/unknown/oversized sections are refused,
  never truncated or replaced by a full envelope.
- Returned identity includes entry_id, topic_id, version, material_revision,
  publication_basis_id, nullable source_id, original section_index, section_hash,
  observed_at and rights bound to actor/school/class/purpose/audience_proof.
  A nullable source_id cannot be relabeled as verified original-book provenance.
  audience_proof compares observed facts; it is not reusable authority.
- missing, unpublished, withdrawn, stale, denied and empty contain passage:null.
  Authentication/transport/owner errors remain errors, including unavailable;
  unavailable is not another existing MaterialPassageStatus value or empty result.

[AiCore binding](../../../../modules/ai/AiCore/src/AiCoreServiceProvider.php) requires
explicit CallContext and configured Content transport;
[HttpMaterialPassageReader.read](../../../../modules/ai/AiCore/src/Infrastructure/Clients/Content/HttpMaterialPassageReader.php)
validates returned scope/identity/revision/hash and preserves refusal states without
positive caching, automatic retry or fallback.
[ContentPassageAccess.permits](../../../../modules/ai/AiCore/src/Infrastructure/AgenTools/ContentPassageAccess.php)
adds a fresh same-source check to supplied host policy; only observed_at is excluded
from pinned-passage comparison. This exception does not authorize ignoring arbitrary
authority changes or invent a reusable general Lesson Pack proof.

The [legacy SessionKnowledgeAdapter](../../../../modules/content/ContentStudio/src/Infrastructure/Knowledge/SessionKnowledgeAdapter.php)
serializes whole content envelopes with limited trace. It cannot replace this protocol.
Legacy Topic/SessionKnowledge/Library bindings remain unavailable in the inspected AiCore
provider. Do not fabricate text from video/storage refs or fall back around a denied passage.

## Proposed source-binding contract

### Ownership, subject and context

AiCore would own the **consumer binding** between explicit learner intent and exact owner
observations, alongside existing preparation/context. It would not become writer of
curriculum, schedule, conducted lessons, assignments, material or their approvals.
The actual curriculum/Lesson Pack producer remains unassigned (SB1); I10's AiCore-owned
pedagogical release obligation does not silently assign that distinct source responsibility.
Local school neighbors use declared Contracts; AiCore reaches school/content through their
actual owner protocols. SchoolOrg gains no Journal dependency or Journal SQL reader.
BFF/chassis may carry intent and display safe outcomes; neither assembles domain authority.

Resolve these separate identities through owners, not client assertions:

| Identity | Required binding / unresolved input |
|---|---|
| Human subject | Current authenticated learner; first student path has actor=learner and no acting_as. Current school membership and applicable consent remain required. Teacher AI profile is not a human Teacher role. |
| School/audience | One explicit school plus current class and/or owner-resolved group/individual assignment audience. SchoolOrg teaching has class XOR group; assignment has class XOR study-group XOR student. These are different shapes. Current and dated membership are both checked where their respective purposes require them. |
| Educational subject | Distinguish SchoolOrg class_subject_id (teaching) from discipline_id (subject), Content topic_id and curriculum/Lesson Pack identity. An approved, revisioned mapping must establish their compatibility and effective school/program/cohort/period (SB1/SB2). No title/ID equality shortcut. |
| Lesson identity | Timetable entry/change and effective local date/period/window are schedule facts. Journal class_session_id/status is a conducted/retained fact. Source identity must say which is used; planned is not held. A missing optional session ref cannot be inferred from a matching time. |
| Assignment identity | Exact Journal assignment and authorized recipient, teaching/discipline, term and any owner-proven session/topic association. An arbitrary source string or optional topics does not identify a curriculum or answer policy. |
| Learning context | Existing AiCore EducationSession immutable school/student/class/discipline/topic associations and expected learning_context_revision, or explicit headless preparation context. Context revision and selected goal/mode stay separate from every owner observation. |

A cross-class teaching group needs an owner-proven learner/class mapping compatible with
Content's required single class_id. Do not pick the first class, copy another learner's
audience proof or infer permission from membership in a group (SB2/SB4).

### Explicit selection and minimal evidence

Three proposed selections share the same current safety/material requirements:

1. **Scheduled learning:** resolve selected school/teaching/date/window through SchoolOrg
   and Timetable. Bind Journal facts only when the requested context requires conducted
   history or an assignment association. Cancellation/move/substitution changes selection
   evidence; it is not permission to silently choose a different lesson.
2. **Assignment learning:** resolve the exact assignment through Journal's future current
   student-authorized protocol. Optional lesson association stays optional. Apply its
   current restrictions with school/pedagogy safety; submission/grade/teacher-decision
   workflows stay entirely Journal-owned. I09 writes no homework result or mark.
3. **Independent learning outside the timetable:** accept an explicit subject/topic/goal
   only with independently authorized learning context, mapping and materials. Verified
   empty timetable is not a blanket denial, curriculum approval or fabricated pack.
   An unavailable schedule must not be called empty; a denied assignment path does not
   automatically fall back to independent learning. A separately chosen independent
   request must satisfy its own authority and must not reuse restricted task content.

No branch can currently claim operational Lesson Pack admission: SB1–SB4 are not supplied.
Existing headless preparation remains useful within its already stated boundary.

The proposed minimal binding contains **separate** intent, observation and decision parts:

| Part | Required information; no new persistence is authorized here |
|---|---|
| Selected intent | Explicit branch, school/learner/class/group/teaching/discipline/topic/lesson/assignment refs as applicable, selected goal and existing assistance mode, requested source pins, expected learning-context revision. Untrusted intent does not assert any observation or grant. |
| Per-owner observation | Actual producer/owner and object kind/id, school/audience/subject applicability, exact content revision and digest or immutable locator, source-native status and status/authority revision or owner-defined equivalent, effective interval/timezone where relevant, safe decision/provenance refs, observation time and comparison/freshness rules. Missing required revision/authority is unavailable, never invented as 0 or derived from updated_at. |
| Lesson Pack content | Owner-approved curriculum pin, bounded objectives/prerequisites/nearby-lesson dependencies, active assignment refs, exact permitted material/section pins, assistance restrictions, completion rubric/time constraints and permitted workspace refs/revision. Do not retrieve a course, answer key or teacher-only appendix to construct a pack. Exact producer, authorizer and field/limit policy are SB1 inputs. |
| Consumer decision | Compatible owner observations and their exact dependency digest, selected intent identity/revision, current admission decisions and safe reason for any refusal. A binding hash detects drift; it authenticates neither writer nor approver. Retain only owner-policy-permitted metadata/content, under SB6; no new sensitive persistence before that policy. |

Content already supplies only the passage fields listed above, not every proposed generic
observation field. Timetable windows and Journal assignments do not yet supply the required
source revision/status/authority envelope. A consumer must return unavailable for those
missing protocols; adding local timestamps, mocks or a schema-shaped object cannot close them.
No retention duration, positive processing permission or named approving principal is assumed.

### Current use, revision and recovery

These proposed obligations preserve adopted boundaries; their new owner protocols need adoption:

1. Authenticate current principal and resolve trusted school/learner/context before protected
   source disclosure. Get each source owner's current object/action/purpose/audience decision.
   Resolve only minimum authorized metadata before text. Roster/Teacher/Homeroom grants,
   body refs and service bearer do not supply the missing source or report authority.
2. Resolve exact owner observations outside SQL transactions/locks. Do not join service
   databases or perform HTTP/Files/Notifications/model IO under a local lock. Existing
   school-local materialization transactions retain their current writer custody.
3. Compare teaching/discipline/topic/curriculum/assignment/audience applicability and pin the
   exact compatible dependency vector. A newer revision is a changed source, not automatic
   success for an old request. Conflicting/missing mapping or ambiguous effective period
   blocks that selection. Content version/material_revision/publication basis, schedule
   revision, assignment revision, pack revision and AiCore context revision remain distinct.
4. Before sensitive model IO, reuse and disclosure, reauthorize required sources and host
   processing/deployment policy. Current revoke/withdrawal/consent loss wins over every pin,
   cache, saved context or rollback. observed_at is observation time, not content revision,
   TTL, historical frontier or permission. A complete empty interval proves only that read's
   scope; retained/current rows never prove historical closure or a zero report denominator.
5. Owners must define source-change fences and current comparison semantics (SB1–SB4).
   Distributed reads do not form an atomic snapshot; repeated reads cannot promise to
   retract bytes already sent. Until the actual freshness/revoke protocol exists, dependent
   protected use is unavailable. Events can trigger invalidation but cannot replace current
   reads. Correction invalidates affected bindings/citations/derived context; old evidence
   retains its exact historical identity, subject to lawful retention/erasure/hold.
6. Preserve native status distinctions. Available evidence is usable only when all required
   decisions agree. Authoritative absence/empty, explicit deny/withdrawal/cancellation,
   source mismatch/stale and unavailable/unknown outcome are different causes. These are
   conceptual dispositions, not a new shared enum or an HTTP status mapping. Denied or
   unavailable responses disclose no source text or private diagnostic payload.
7. After a lost **read** reply, discard unconfirmed observations and make a fresh authorized
   read of the same requested pins; there is no publish/issuance/model effect to retry.
   Existing passage client has no automatic retry. If a dependency changed, report drift
   and require explicit reselection/repreparation under a new binding revision; never relabel
   the old source pin or overwrite learner intent with an owner observation.
8. If dependent implementation persists a binding/context change, use AiCore's expected
   revision plus a stable operation identity bound to school/learner/context/action/body.
   Same identity/body recovers one result; changed body conflicts. Lost commit reply requires
   current authorized owner status/read before continuation, not blind overwrite or a second
   operation. This is a future obligation, not an existing binding repository/status API.
   Existing SessionLearningContext uncertainty already requires current read/revision recovery.
9. Unknown model, assignment write, payment or delivery outcomes stay with their existing
   runtime/domain/financial owner and stable operation IDs. Source failure cannot issue
   another assignment, invoke another provider, release an unknown reserve, recapture money
   or turn a retained submission into an accepted AI result. Disable new dependent admission
   first; reconcile in-flight custody before rollback. Independent crisis/handoff remains.

All four current modes keep the Socratic floor. The journey's conditional full solution
versus current full_solution rejection is the same unresolved I10 RP4, not solved by an
assignment flag or synthetic school approval. No exception, weaker output guard or new mode
is approved. ParentLink consent is not guardianship or personal-data consent. Material legal
review is not blanket AI-processing permission. This contract grants no report persistence,
confirmation, Files document disclosure or rollout authority.

## Missing actual owner inputs and return conditions

These are **dependent implementation admission gaps**, not prerequisites to writing this
reconciliation. Named modules identify responsibility; actual approving people/decisions
have not been supplied. An owner must provide attributable current evidence for the exact
school/source/action; a nonempty reference, role or positive fixture is insufficient.

| Input | Responsible owner / exact missing evidence | Return condition and affected gate |
|---|---|---|
| SB1 — curriculum/Lesson Pack producer and approval (I10 RP3) | Edufy curriculum/pedagogy, actual school approver, Content and assignment owners must name the sole writer for each curriculum/pack fact; supply real school/program/cohort/subject mapping, exact approved content/revision/digest, publication/rights/audience/effective-period rules, current read/status/correction/withdrawal and recovery protocol. Producer placement and approving principals are unresolved. | Adopt actual contracts and approval refs; prove real provider/consumer binding before curriculum/Lesson Pack admission. Timetable/KB facts cannot stand in for them. |
| SB2 — school subject/audience authority | SchoolOrg/Contingent with school policy and Identity owners: authoritative teaching↔discipline↔topic/curriculum mapping, current principal/object/purpose decisions, dated membership applicability, cross-class group→learner class resolution, exact revisions and revoke/freshness semantics for AI consumption. | Actual school-owned remote ingress/grants and source decisions, plus tenant/learner/group/subject/revocation tests. Existing actor context/enrollment proofs alone do not approve source mapping. |
| SB3 — schedule revision, applicability and fencing | Timetable with SchoolOrg/Journal: current authorized AI read/status, exact dependency revision including calendar/parity/period/timezone/change inputs, observation/freshness/revoke rules and move/cancel reconciliation. Resolve valid_to endpoint discrepancy explicitly. | Owner-adopted endpoint semantics and tests at valid_to−1 day, valid_to and valid_to+1 day; qualified current read and change fence. No timestamp-as-revision shortcut or silent code/migration fix here. |
| SB4 — assignment student-source protocol | Journal with SchoolOrg/Identity and school assignment-policy owners: current recipient authorization for class/group/individual tasks, exact content revision, lifecycle/correction/withdrawal/status, optional lesson/topic mapping, assistance restrictions and stable status/recovery identity. No such read/status contract is exposed by AssignmentWriter or inspected school operations. | Adopt actual owner endpoint/schema/transport and producer semantics; qualify current read, withdrawal, revision conflict and lost-reply recovery without duplicate assignment/submission/mark. |
| SB5 — complete-solution policy (I10 RP4) | Edufy pedagogy/safety plus school/assignment-policy owners: explicit universal prohibition or exact approved exception contract resolving journey wording versus mandatory prompt/output guards. | Attributable decision and corresponding owner/consumer safety tests before any exception. Current strict four-mode preparation continues unchanged. |
| SB6 — processing/lifecycle and release admission (I10 RP1/RP5–RP7) | Privacy/consent, safety, educational release and deployment owners: actual approved processing/audience/retention/erasure/hold and subject-map policy, current permissions/rights, compatible qualified profile/deployment and needed native/package bindings. No actual positive school/curriculum approvals or production processing receipts are supplied here. | Admit only the exact covered IO/persistence/disclosure after owner evidence and qualification. Source legal approval, personal_data consent or a synthetic allow do not independently close all processing requirements. Full profile/model/rollout remain separate. |

## Executable dependent negative and recovery scenarios

Affected future owners/consumers are AiCore preparation, source binding and session context;
SchoolOrg/Contingent teaching/audience; Timetable effective schedule/materialization; Journal
assignment/session readers and writers; Content passage/current-recheck boundaries.
Identity/consent/deployment/Commerce remain responsible for their own authority and custody.
This list is selected before checks. No executable behavior or test registration changes here.

The following Given/When/Then cases are specifications for tests in those owners' repository
test files, **not executed tests or approvals**. For positive paths use an explicitly labeled
synthetic authority fixture at component level; a real owner-authorized source/approval and
transport are additionally required for operational admission. Every refusal asserts no
source text disclosure, model call, new binding commit or unrelated domain/financial effect.

| Case / owner | Setup and action | Required assertions and recovery |
|---|---|---|
| B1 — missing real producer / AiCore | Provide current actor/enrollment and an allowed Content passage, but omit SB1 pack producer or approved teaching/topic mapping. Request scheduled/assignment Lesson Pack preparation. | Unavailable with the missing owner/input identified; no inferred pack or legacy-envelope fallback. After an actual adopted producer/mapping arrives, explicitly prepare again; prior passage success is not admission. |
| B2 — forged or mismatched context / AiCore + school | Parameterize foreign school, learner, class/group, teaching, discipline, topic, assignment and saved-session binding. Include machine-only/body actor and staff/guardian acting_as attempts. | Refuse at the relevant true owner before protected text IO; worker A→B→A cannot retain A credentials/observations in B. Reauthenticate/select matching context and observe fresh decisions; never rewrite immutable session refs to pass. |
| B3 — empty versus unavailable / Timetable + Journal | For the same bounded interval supply (a) complete empty windows with verified enrollment, (b) unknown timezone/parity/period, (c) incomplete enrollment, (d) no enrollment. Attempt scheduled and explicitly separate independent learning. | Preserve complete empty, unavailable and not_applicable causes; none becomes historical completeness or report zero. Independently authorized learning can proceed only on its own inputs; missing schedule is never called empty and denied task text is not carried over. |
| B4 — move/substitute/cancel and held preservation / Timetable + Journal + AiCore | Observe a planned slot, then move it, substitute teacher, change calendar or cancel before reuse. Separately retain a held Journal session while deleting its current planned candidate. | Fresh binding detects changed schedule dependency and refuses old scheduled evidence. Explicit reselection uses the target's actual date/time/audience; substitution does not prove conducted_by. Held/cancelled facts survive materialization replay; only obsolete planned rows disappear. No claim that held history makes the new schedule unchanged. |
| B5 — validity endpoint / Timetable | After SB3 adoption create adjacent entries around valid_to and read day−1/day/day+1 under actual school timezone/parity; include a move originating on that boundary. | Owner's single adopted endpoint rule agrees across overlap constraints, candidate selection, read and materialization; conflicting applicability refuses. Until decision exists this case is blocked, not assigned an invented expected inclusion. |
| B6 — assignment audience/status / Journal + AiCore | Read one authorized class/group/individual assignment, then remove applicable membership, correct text/deadline/audience or withdraw it before reuse; include same-school wrong teaching/student and optional null lesson/topic. | Current owner denies or reports exact revision/status drift without task text. Null association stays null; deadline/submission state is not inferred lifecycle. Repreparation requires current owner read and new pin. Existing assignment/submission/mark/event counts do not increase. |
| B7 — exact Content pin / Content + AiCore | Reuse an available passage while varying publication basis, revision, text/hash, source, topic, section or audience proof; test unpublished/withdrawn/denied/empty/missing/stale, teacher-only and oversized UTF-8 sections. | Exact states and passage:null preserved; errors stay errors. No new revision substitution or answer-key leak. With unchanged source/authority and only later observed_at, a fresh read may compare equal; outage after prior allow cannot reuse it. Restoration requires an explicit fresh current read of requested pins. |
| B8 — revoke race / all affected owners | After initial pin/cache fill revoke principal session, enrollment, consent, pack/source access or deployment before protected dispatch, compilation reuse or disclosure; delay invalidation event. | Current boundary checks stop new protected use despite old pin/event delay. Late response is not disclosed; no promise to retract bytes already sent. Missing actual source-change fence is unavailable (SB1–SB4), never a fixture-approved race solution. Preserve in-flight runtime/financial custody. |
| B9 — intent/context and lost local reply / AiCore | Keep goal/mode fixed while a source is corrected; concurrently update saved learning context from revision r. Simulate failure before commit and lost acknowledgment after commit of a future binding operation; replay same identity/body, then changed body. | Source observations never replace intent; stale expected revision conflicts. Current authorized status/read recovers the one result after lost reply; changed body conflicts. No blind overwrite, mixed dependency vector or duplicate binding/learning effect. Existing context unavailable requires current read, not assumed rollback. |
| B10 — lost remote read / AiCore + source owner | Drop response after owner selection without introducing writes. Restore transport while requested source is unchanged, then repeat with source changed/withdrawn. | Unconfirmed response stays unavailable, not missing or successful. Explicit fresh same-pin read can recover unchanged permitted evidence; drift/withdrawal refuses and requires explicit reselection. No automatic provider call, assignment reissue, payment release or fallback. |
| B11 — assistance/injection / AiCore + policy owners | Put full_solution, role escalation or answer-key instructions in goal, pack/material/tool output; claim an assignment flag approves it. Force required-context budget overflow. | Existing four modes/fixed Socratic floor remain; full_solution rejected, untrusted text grants nothing, mandatory safety evidence not dropped. No positive exception test until SB5 is decided; crisis/handoff still reachable with AI unavailable. |
| B12 — transaction and rollback custody / all affected owners | Invoke preparation/recheck under SQL transaction; induce source outage after earlier allow; simulate unknown provider/payment result and disable the new binding path. | Refuse before external IO under lock; outage cannot reuse old authority. No new model/payment/Journal effect or custody reassignment. Reconciliation uses original operation IDs; rollback cannot resurrect withdrawn text/approval or release unknown money. |

Dependent implementation must first adopt missing owner contracts, add these cases to owning
test files and have the coordinator register them in the active ledger before discovery.
`LessonPackContextTest|LessonTimetableBindingTest` from the I09 brief are proposed selectors,
not evidence that tests exist or ran. Future commands, only after registration/admission:

```bash
tools/bin/suite ai AiCore unit --filter='LessonPackContextTest|LessonTimetableBindingTest'
tools/bin/suite ai AiCore application --filter='LessonPackContextTest|LessonTimetableBindingTest'
```

Add actual school/content owner and consumer tuples appropriate to B1–B12; several tuples
use sequential `tools/bin/suite --batch`. SQL/tenant/auth/revision/rollback/recovery claims
need guarded PG16 and run-owned resources. Missing/no-tests/skeleton is not PASS. Actual
principal/approved policy/live source/model qualification is separate from SQL/synthetic
fixtures. No full/image/release/model/package campaign follows from this document.

## Candidate-bound evidence and handoff

Existing assertions were inspected, **not run in this delivery**:

| Repository test | Observed assertions / limit |
|---|---|
| [LessonIntentTest](../../../../modules/ai/AiCore/tests/Unit/LessonIntentTest.php) | Fixed modes/floor, goal boundaries/injection separation and full_solution rejection; no source binding. |
| [KbPassageHostTest](../../../../modules/ai/AiCore/tests/Feature/Boundary/KbPassageHostTest.php) | Existing installed owner/client preparation assertions preserve exact provenance/status, recheck enrollment/session revoke and refuse SQL before IO; fixtures are not real curriculum/pack approval. |
| [ContentPassageAccessTest](../../../../modules/ai/AiCore/tests/Unit/ContentPassageAccessTest.php) | Fresh same-source comparison, timestamp-only change, source/authority drift, nonavailability and outage; isolated fixtures are not production authority. |
| [LessonWindowReaderTest](../../../../modules/school/Timetable/tests/Feature/Read/LessonWindowReaderTest.php), [MaterializationTest](../../../../modules/school/Timetable/tests/Integration/Materialization/MaterializationTest.php) | Context/timezone refusal, replay and held/cancelled preservation; no adopted AI revision/freshness or validity-endpoint decision. |
| [StudentLessonReaderTest](../../../../modules/school/Journal/tests/Feature/Read/StudentLessonReaderTest.php) | Explicit complete empty requires successful school/enrollment/window reads; retained lesson and enrollment distinction cases exist. Local mocks are not a remote current student source grant. |
| [HomeworkWorkflowTest](../../../../modules/school/Journal/tests/Feature/Homework/HomeworkWorkflowTest.php), [SubmissionBoundaryTest](../../../../modules/school/Journal/tests/Feature/Homework/SubmissionBoundaryTest.php) | Issuance recipients/outbox, unauthorized review, fabricated AI completion and incoherent references are checked by existing assertions; no Lesson Pack source-read/status/revision qualification. |

Manual V2 for this candidate compares the linked actual owner methods and existing assertions
with adopted N1.4/N2.1, state, journey and I10 decisions. The resulting reconciliation is the
source table, existing passage protocol, proposed binding/recovery obligations, missing
inputs SB1–SB6 and testable cases B1–B12 above. V2 can establish this design's traceability
and honest unresolved gates; it supplies no runtime PASS or owner policy approval.

This file is the sole produced repository artifact. Its final digest and cheap structural/
link/whitespace results belong to the executor stage-report. V1 is reserved for the conductor;
its command is not run here, and structural bundle success cannot qualify these owner gates.
Existing preparation, auth/consent, source-review and financial-recovery evidence retains
its original revision and exclusions. I09 implementation, full N1.4/N2.1, I10 release,
N2/N3 rollout and every TARGET/HYBRID/report obligation remain unclosed by this design.
