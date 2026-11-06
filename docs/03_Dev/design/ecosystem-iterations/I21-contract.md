# I21 prerequisite — H02 human held-review authority and recovery contract

Date: 2026-11-06. **Design prerequisite only; proposed protocol, no implementation or
production approval.** Source checkout HEAD: `481156d15b80af94e3bdf1f648609dc90484e30d`;
the worktree was clean before this document. Only this file is delivered.

## 1. Retained outcome and evidence boundary

[I19 §H02](I19.md#h02--persistent-human-decision-on-a-held-check) maps
“Постоянное решение человека по удержанной проверке” to retained **F08-rest**, with
disposition `external-input`: Moderation and Identity lack the trusted human producer
and current document-moderator policy. [Current remaining](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md)
keeps legacy §2 distinct from documentary reviewer admission (§1), current sanctions
(§9) and school-document approval. The [Product Followup](../../Product_Followup_Brief.md#постоянное-решение-человека-по-удержанной-проверке)
requires a real hold → human allow/reject → current Government observation, including
foreign/former moderator denial, changed document, stale decision and durable audit.

The [I21 brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I21.md)
names I19, `confirmed_held_decision_gap` and proposed `HeldReviewHumanDecisionTest`.
This execution-input supersedes its implementation mode and `I21.md` output path.
The source findings below describe the gap; they are not native predecessor acceptance
receipts. No receipt for `confirmed_held_decision_gap` or native I19 acceptance was
provided, and no permitted native plan read API is available here. The coordinator
must bind those receipts before dependent implementation, without rewriting this run's
history or inferring acceptance from a prepared input.

The bounded target is one Government `ministry_staff_verification` documentary hold
and its exact Moderation prescreen revision. The design preserves the parent DoD in
[delivery-packets](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md):
an owner component or design acceptance does not close the retained outcome. There is
no new master plan, permission, route, schema, migration, runtime test or ledger entry.
H01 applicant staging, school reports, sanctions, Files approval and AI confirmation
remain separate obligations.

Terminology throughout: **existing** means inspected source, **adopted** means an
explicit accepted decision, **proposed** means this dependent contract, and **missing**
means an owner input in §8. A proposed requirement is not authorization to implement it.

## 2. Existing owner facts and adopted decisions

Source links below use repository line anchors at the HEAD above. Context passports
are orientation; executable definitions settle their older implementation descriptions.

| Evidence | Existing behavior and precise limit |
|:--|:--|
| [Moderation context](../../../../modules/moderation/Moderation/CONTEXT.md), [Identity context](../../../../modules/identity/Identity/CONTEXT.md), [Government context](../../../../modules/government/Government/CONTEXT.md) | Moderation owns held rows and prescreen verdicts; Identity owns principal/session proof; Government owns its verification, basis generation and appointment decision. General human-moderator policy remains separate from school-sanction proofs. |
| [ResolveHeldContent::execute, L25](../../../../modules/moderation/Moderation/src/Application/Queue/ResolveHeldContent.php#L25), [queue resolve, L34](../../../../modules/moderation/Moderation/src/Application/Queue/ModerationQueueService.php#L34) | One local transaction calls queue resolution and `completeHeld`. The queue stores resolved status, nullable actor/time and mapped body. There is no command ID, caller/principal admission, expected revision or immutable human decision history here. Queue lookup has no explicit row lock. |
| [PrescreenDecisions::completeHeld, L306](../../../../modules/moderation/Moderation/src/Application/Boundary/PrescreenDecisions.php#L306), [current view, L447](../../../../modules/moderation/Moderation/src/Application/Boundary/PrescreenDecisions.php#L447) | Looks up active held verdict by held ID, updates verdict/revision and writes `moderation.prescreen.held_resolved` audit with actor and verdict. A missing matching verdict returns null. Completion itself supplies no principal/object admission, expected-revision fence or resolution outbox. Current means active, current policy and no newer known object revision; it cannot see an unreported Government basis edit. |
| [HeldContent, L14](../../../../modules/moderation/Moderation/src/Domain/Models/HeldContent.php#L14), [PrescreenVerdict, L12](../../../../modules/moderation/Moderation/src/Domain/Models/PrescreenVerdict.php#L12) | Held ID, `request_id` and nullable `case_id` are distinct. Body/original body are hidden from ordinary serialization. Verdict stores owner/object/revision/hash/policy and mutable verdict revision. These fields alone do not attest a human decision. |
| [wire catalog, L285](../../../../contracts/moderation/http/v1/operations.json#L285), [resolve-held request schema](../../../../contracts/moderation/http/v1/prescreen-gate.resolve-held.request.schema.json), [handler, L151](../../../../modules/moderation/Moderation/src/Presentation/Internal/ModerationHandlers.php#L151), [bindings, L237](../../../../modules/moderation/Moderation/src/ModerationServiceProvider.php#L237) | `moderation.prescreen_gate.resolve_held` is a query at `/internal/v1/prescreen-gate/resolve-held`, bound without human-command admission hooks. Its resolution body lacks exact held/request/object/revision binding. It calls `PrescreenGate`, not `ResolveHeldContent`. |
| [PrescreenAdapter::resolveHeld, L131](../../../../modules/moderation/Moderation/src/Application/Prescreen/PrescreenAdapter.php#L131), [VerdictMapper::mapResolution, L32](../../../../modules/moderation/Moderation/src/Application/Prescreen/VerdictMapper.php#L32), [port, L17](../../../../modules/moderation/Moderation/src/Contracts/PrescreenGate.php#L17) | Despite the port comment, implementation only maps allow/reject/other to published/rejected/held. It can accept caller-provided original/replacement text. A mapped published result does not persist a decision or grant publication. Unknown input is not a valid human decision command. |
| [RescreenHeldJob::handle, L17](../../../../modules/moderation/Moderation/src/Application/Queue/RescreenHeldJob.php#L17) | Automated rescreening also calls the local resolver with `actorId=null`; a continued hold can replace the held row's request/case. It must remain distinguishable from a human, and its request rebinding must be considered by future human concurrency fences. |
| [HttpActorPrincipals, L21](../../../../modules/moderation/Moderation/src/Infrastructure/Clients/Identity/HttpActorPrincipals.php#L21), [exchange, L18](../../../../modules/identity/Identity/src/Application/Principals/ExchangeActorCredential.php#L18), [validate, L22](../../../../modules/identity/Identity/src/Application/Principals/ValidateActorCredential.php#L22) | Moderation online-validates an opaque credential for audience `moderation`. Identity issuance requires its current session; validation checks audience, credential/session expiry and revoke, principal/session revisions and account state. Unscoped proof identifies an account; it grants no document-review permission. The existing Moderation account-ID adapter alone does not expose a complete proposed expiry/freshness observation. |
| [HttpPlatformModerationReader, L12](../../../../modules/moderation/Moderation/src/Infrastructure/Clients/Identity/HttpPlatformModerationReader.php#L12), [known grants, L131](../../../../modules/identity/Identity/src/Presentation/Internal/GlobalGrantsHandlers.php#L131), [Identity binding, L163](../../../../modules/identity/Identity/src/IdentityServiceProvider.php#L163), [unavailable provider, L10](../../../../modules/identity/Identity/src/Infrastructure/Composition/UnavailablePlatformModerationReader.php#L10) | Reader asks `club_vetting.review` with fresh observations. Known global grants are platform administration, privacy review, club vetting and school creation. The platform-moderation provider explicitly throws `platform_moderation_provider_not_implemented`. None is an adopted H02 document-moderator grant. |
| [CommandAdmission::admit, L17](../../../../modules/moderation/Moderation/src/Application/Boundary/CommandAdmission.php#L17), [custody migration, L44](../../../../modules/moderation/Moderation/database/migrations/2026_10_17_010000_create_mod_wire_commands.php#L44) | Existing commands have immutable caller/operation/input/authorization admission, PostgreSQL outcome custody and at least seven-day outcome retention. This is reusable machinery, not a human-command producer or an approved permanent human-decision retention policy. |
| [ReadPendingSnapshot::execute, L29](../../../../modules/moderation/Moderation/src/Application/Queue/ReadPendingSnapshot.php#L29) | Sensitive snapshot read requires current privacy authority, an exact open Moderation `Report` case, tenant/content binding, TTL and audit before disclosure. A Government `case_id` holding a held-row UUID cannot substitute for that Report. |
| [HttpPrescreenPort::start/current, L31](../../../../modules/government/Government/src/Infrastructure/Clients/Moderation/HttpPrescreenPort.php#L31), [status schema](../../../../contracts/moderation/http/v1/prescreen.status.response.schema.json) | Government sends its basis revision/hash; returned prescreen ID becomes Government request ID and held ID becomes Government case ID. Current read matches request, case and basis revision, active/current and completion for non-held outcomes. Status exposes no immutable human decision ID, reviewer authority receipt or human/automation distinction. |
| [applyModerationResolution, L219](../../../../modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php#L219), [locked transition, L422](../../../../modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php#L422), [guards, L66](../../../../modules/government/Government/src/Domain/Fsm/Guards/MinistryVettingGuard.php#L66) | Resolution payload is only a wake-up hint. Government rereads current Moderation outside SQL, then rechecks captured local subject/basis/request/case under lock. The existing local observation budget is two seconds. Hold cannot set approval prerequisites; allow resumes `in_review`, reject requests changes. |
| [Government reviewer policy, L49](../../../../modules/government/Government/src/Domain/Fsm/Policies/MinistryVettingPolicy.php#L49), [ReviewerPreparation::currentPrescreen, L267](../../../../modules/government/Government/src/Application/Vetting/ReviewerPreparation.php#L267), [Identity routes, L12](../../../../modules/identity/Identity/routes.php#L12) | A current non-candidate platform administrator is a Government reviewer. Documentary preparation separately checks current prescreen. Interactive relay routes cover Government approval/status only, with no H02 held-review relay. |
| [revoke, L327](../../../../modules/moderation/Moderation/src/Application/Boundary/PrescreenDecisions.php#L327), [revoke admission, L64](../../../../modules/moderation/Moderation/src/Presentation/Internal/ModerationHandlers.php#L64), [event subscribers, L92](../../../../modules/moderation/Moderation/resources/events-registry.json#L92), [Government consumes, L51](../../../../apps/government/service.json#L51) | Existing allowed-verdict revoke increments revision, audits and emits `moderation.verdict.revoked`; wire authority uses the separate sanctions policy. Declared subscriber is `content.kb_revision_withdrawal`; Government declares request/status consumption, no human-resolution or verdict-revoked consumer. No automatic Government post-approval revoke effect is established. |

**Adopted D1/A is bounded.** The [accepted reviewer admission design](../../Government_Reviewer_Admission_Design.md#government-documentary-reviewer-admission)
and [owner decisions](../../Owner_Actor_Authority_Questions.md) authorize one interactive
Government documentary approval with separate ephemeral government/files credentials
for one canonical account. They do not authorize a Moderation relay, document-moderator
grant, backend delegation or cookie forwarding. That design explicitly retains the
post-final-owner-response revoke race. Its Government freshness/lock parameters must
not be silently adopted as an H02 principal or policy protocol.

[AiCore](../../../../modules/ai/AiCore/CONTEXT.md#proposal-boundary), the
[state contract](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md#два-разных-решения-человека) and
[journey](../22_TEXT_TEACHER_JOURNEY.md) keep principal proof, current owner permission,
proposal confirmation and domain decisions separate. AI task confirmation, school
Teacher/Homeroom roles, ParentLink consent, privacy review, club vetting, Government
reviewer status and Files K2 EXECUTE cannot replace H02 authority. A hold grants no
content disclosure, and Q05 scanning stays retired.

## 3. Proposed authority and read boundary

Moderation is the sole writer of the H02 decision and its current verdict projection;
Identity remains the principal/session owner. Government is the source of its current
verification/basis and the consumer of Moderation observations. No BFF, chassis,
Government handler or Identity relay becomes a second moderation writer.

Before discovery of a case, snapshot read, new decision, correction, revoke, status or
replay disclosure, the acting owner must obtain both:

1. **Current principal proof:** authenticated allowlisted service caller plus the human's
   ephemeral audience-`moderation` credential, validated online through Identity. The
   canonical account is derived from that proof. Actor/role/account IDs in request data
   cannot select it. Expired, revoked, blocked, deleted or merged principals deny;
   unanswered validation is unavailable. A refreshed credential for the same account
   does not change the logical decision identity.
2. **Current object/action permission:** an answer from the approved H02 authority
   issuer, bound to that account, owner/object, held/request tuple, platform or exact
   tenant scope, action and purpose. It must identify policy and grant/assignment
   versions, withdrawal state and the applicable observation/expiry bounds. If the
   adopted policy does not require assignment, the authoritative answer must explicitly
   establish that fact; absence of assignment data is not an implicit grant.

The issuer, assignment/conflict-of-interest rules, grant source, permission names and
positive production provider are **missing M1**. Actions `read`, `decide`, `correct`,
`revoke`, `decision-status`, `audit-read` and `reconcile` here are proposed semantic
obligations, not registered operation IDs. Permission for one never implies the others.
In particular, Government's non-candidate rule is not copied into moderator policy.

The observation is invocation-local, carries its source/version and observation time,
and expires before credential or permission expiry. It is refreshed after any external
preparation and checked after every blocking local lock and before commit. Numeric
freshness and lock budgets require M2; no TTL is invented here. Local assignment/policy
versions, if owned by Moderation, are rechecked under its lock. No owner HTTP, Files,
Notifications or provider IO runs in a SQL transaction or retry closure.

**Sensitive read is a separate admission.** Missing M3 keeps H02 content unavailable.
Read only the exact authorized snapshot slice or exact Files version/hash, with approved
purpose, subject/minor handling, retention and audit before disclosure; fail if the audit
cannot be retained. Do not use caller-supplied `original_body`, `content_out`, a generic
pending-queue list, the Files hold, or Government's case UUID as a disclosure capability.
The existing Report-case privacy read is reused only where its real prerequisites hold;
the no-Report H02 case requires its own adopted owner protocol, not a fabricated Report.
Never persist credentials, cookies, bearer tokens or authorization headers in command
hashes, models, audit/outbox, jobs, status, logs, traces or test evidence.

## 4. Proposed exact binding and command identity

Symbols describe a logical owner contract, not a wire schema to install in this change.

| Symbol | Binding and source |
|:--|:--|
| `V`, `B`, `H` | Government verification UUID, committed `basis_revision`, and SHA-256 of the exact body generated by `HttpPrescreenPort`: JSON `{content, media}` with its existing encoding. No reconstruction from a “latest” file or display text. |
| `S` | Government's persisted initial prescreen wire operation UUID. On a resumed start it stays the same; it is not assumed equal to the returned prescreen ID. |
| `R` | Moderation `PrescreenVerdict.id`, returned as `prescreen_id`. After start, Government `request_id=R`; the matched held row must have `request_id=R`. |
| `Q` | Moderation `HeldContent.id`; verdict `held_id=Q`; Government `case_id=Q`. This alias does not make `Q` a Moderation Report case ID. |
| `C` | Actual nullable `HeldContent.case_id` / applicable Moderation Report reference. Record and validate the actual linkage, including explicit null; never fill it with `Q` merely to satisfy a read guard. |
| `P`, `E` | Owner-selected prescreen `policy_version` and expected current verdict `revision`. Neither is `B` or a timestamp. H02 authority policy has a separate identity/version. |
| `T` | Exact tuple: `(owner=government, object_type=ministry_staff_verification, object_id=V, scope, B, H, R, Q, C, P, E)`. The selected Government path has platform scope and `school_id=null`; it acquires no school authority. |
| `D`, `A` | Stable human command UUID and canonical human account derived from current proof. Admission key includes authenticated caller service and `D`; bind operation kind and `A` immutably as well. |

Before a new decision, load the committed Moderation tuple through owner code: one
matching active, committed, held verdict; matching held row still held; exact request,
case/null, scope, hash, policy and expected verdict revision; no newer known object
revision. Lock and recheck both records in a consistent owner-defined order. Automated
rescreen request rebinding, parallel human completion, correction and revoke must obey
the same serialization fence. A missing verdict is conflict/unavailable, never a successful
queue-only resolution. Original `source` labels or a nonnull `resolved_by` do not prove
the caller was human.

Government must reject a decision for an old basis even if Moderation has never seen
the new basis. For moderation-side current object admission, M4 must provide an
authorized Government-owned observation or equivalent accepted revision protocol;
the Files-only visibility callback is not one. Moderation can atomically fence only its
own recorded tuple. A remote basis change after its last response is a residual race,
not a distributed lock; Government's own final basis check remains essential.

The proposed initial human payload selects **allow or reject on the unchanged exact
revision**, with a bounded reason code/note according to M5. Reject needs a nonempty
reason; unknown/hold is not a terminal human decision. Editorial body replacements are
outside this target: changed content requires a new owning basis/revision and prescreen.
All values supplied by a caller are expectations to compare with owner facts.

The immutable nonsecret command input hash binds operation kind, `A`, `T`, choice,
reason and any correction/revoke predecessor. It excludes credentials, correlation IDs
and observation timestamps; refreshing those cannot mint a new decision. Changed
actor, body, scope, target or expected revision under `D` conflicts/denies without a
second effect. Two reviewers using different command IDs still compete on `T/E`;
only one may commit its first completion. Exact wire error/status mappings, schema
versioning and route names require M2; existing `resolve_held` must not silently change
from a mapping query into a human command.

## 5. Proposed durable decision, audit and recovery

Use the existing owner-local admission/registry mechanisms where compatible, after
adopting the missing human ingress. Authorization runs before admission, effects and
every replay/result lookup. Reusable custody does not authorize a caller or satisfy
permanent retention by itself.

1. After authorized minimal binding reads, retain immutable `(caller, D, operation,
   A, input_hash, T)` admission in a short local transaction before any external
   preparation. Read/authority observations are not reusable grants. Admitted work
   without an effect remains distinguishable from a committed decision.
2. Perform necessary current owner observations outside SQL; refresh proof and object
   permission. Under the final local fence, recheck expiry/freshness, local authority
   versions, original admission and exact locked tuple. A stale tuple cannot be rebound
   under `D`. No provider generation or second prescreen request is part of completing
   this already held decision.
3. In **one Moderation transaction**, append the immutable human decision record,
   update held status/actor/time and verdict/revision, write decision audit, retain
   command outcome and enqueue the proposed resolution fact for delivery. Any failed
   audit/outbox/outcome/held/verdict write rolls back all those effects. Do not preserve
   the existing queue-only success when `completeHeld` returns null.
4. Return a bounded receipt only after commit: decision reference, `D`, input hash,
   exact target binding, before/after verdict revisions, human decision kind, disposition
   and decision commit time. Status separates this **historical command outcome** from
   **currently applicable verdict** and Government's separately observed state. Neither
   an HTTP success nor a mapped `published` state means Government approval or delivery.

The proposed append-only decision/audit evidence contains `A`, decision kind (`human`
versus automated rescreen), caller/operation, exact tuple, disposition/reason reference,
authority issuer/policy/grant/assignment observation references and versions, before/after
revisions, commit time and any predecessor/supersession/revoke reference. Sensitive text
is kept only in the approved owner store; routine audit/outbox/status contain bounded
references rather than the held body. Actor credentials and credential fingerprints are
not decision evidence. Audit observation times remain distinct from content and policy
revisions. Existing queue/verdict rows and actor/time fields do not provide this history.

| Failure or retry | Proposed retained outcome and permitted recovery |
|:--|:--|
| Failure before admission or final transaction rollback | No decision/effect. If an admission exists, keep its exact binding; retry the same command only after fresh authority and exact tuple checks. No successful delivery record. |
| Commit succeeds, HTTP reply is lost, process restarts | Outcome is unknown to the client. Authorized status/replay of the same `D` returns the original receipt; one decision, one revision advance and one resolution fact. Never create a new `D` to hide uncertainty. |
| Same `D` with a new credential for the same authorized account | Reauthorize current rights, preserve input/decision identity; return authorized history and separately current applicability. A saved allow must not bypass revoke or a newer revision. |
| Opposite choice, another actor/caller/scope or changed binding under `D` | Conflict/deny, preserving the first admission/outcome and any winner. Do not mutate a retained command into a correction. |
| Authority, principal or content-read permission is withdrawn; Identity/issuer unavailable | No new decision, disclosure or privileged replay. Keep custody; denied access does not erase an already committed outcome or prove it failed. Recovery access requires M6's explicit bounded reconciliation authority, not a service-only bypass or actor substitution. |
| Delivery timeout, duplicate or reordering after decision commit | Moderation keeps its outbox and decision IDs. Government retains its own inbox/work identity, rereads current status and fences its own binding. ACK only durable consumption; retry the same delivery, never call the human command again. |
| Unknown remains beyond a retry horizon | Bounded backoff/operator-needed with original IDs and evidence, no automatic discard, new prescreen or guessed compensation. Retry/access budgets and an authorized operator are M5/M6 inputs. |

“Permanent” here requires durable decision/history across restarts, correction and
recovery; it is **not approval to retain personal data forever**. M5 must adopt actual
decision/audit/content retention, erasure/hold exceptions, legal purpose and recovery
access. Existing immutable wire custody has a seven-day minimum, not that policy.
Legacy null-actor resolutions cannot be backfilled as human approvals from their shape.

## 6. Proposed correction and revoke contract

Initial decisions are immutable. A correction is a new authorized command with a new
ID, explicit predecessor decision and exact current expected revision, appended reason
and its own audit/outbox/outcome. It cannot rewrite the original actor, choice, body or
receipt. Which corrections are permissible, who may issue them, whether a second
reviewer is required and whether a rejected item can be reconsidered require M6.
Until adopted, no opposite-decision replay or automatic reopen is permitted.

For the allowed → revoked case, reuse the existing local revoke projection/audit/outbox
only after establishing the H02 revoke permission and exact decision/revision binding.
The current wire sanctions authorization is not that permission. An already revoked
projection returning early does not remove the requirement to check current actor and
immutable command binding. Revoked is negative/noncurrent; it does not silently create
a fresh hold or delete the original decision. Same-command retries add no second
history, revision advance or event; an obsolete command cannot overwrite a correction.

Credential/grant withdrawal and verdict revocation are different facts. Withdrawal
blocks new effects/reads; whether it invalidates earlier decisions or triggers review
is an M6 owner policy. No retroactive invalidation is inferred. A new content revision
invalidates old applicability and needs its own prescreen, preserving previous history.

Cross-owner principal, permission and object observations are point-in-time facts.
The design claims no atomic revocation across Identity, Moderation and Government.
An observation expiring during a lock wait must abort locally. A revoke after the final
successful remote response can race a local commit; the next admission rereads current
facts. Government's existing accepted residual race remains visible (§7); extending
that risk acceptance to the new H02 authority protocol requires M2/M7, not assumption.

## 7. Government consumer, delivery and post-approval boundary

Preserve the actual consumer path: a resolution signal identifies `V/R/Q/B`, but its
allow/reject payload is untrusted as authority. Government loads its own verification,
checks `prescreen_hold` and matching `R/Q`, reads current Moderation status **outside
SQL**, and under its own lock rechecks captured subject, basis revision, request, case,
completion, status and observation deadline. Only active/current/complete allowed for
that binding resumes `in_review`; rejected follows `changes_requested`. Held, incomplete,
missing, malformed, revoked, changed-policy/stale or unanswered observations cannot
authorize approval. Government still owns every documentary reviewer/Files/appointment
check; completion grants neither publication, file download nor membership by itself.

The current response has no human provenance field. The proposed human receipt must
remain traceable to the exact verdict revision; M4 must adopt how Government obtains
that decision-kind/reference if its H02 admission requires human completion. Do not
pretend today's status schema carries it or trust an actor ID from a signal. Synthetic
completed-verdict fixtures can exercise current consumer guards but cannot establish
this producer/admission chain.

**Delivery is proposed, not connected.** M4 must adopt the semantic resolution fact,
payload/schema/transport, authenticated sender, consumer registration, inbox/ACK/retry
and outage reconciliation. A durable Moderation outbox plus Government-owned inbox/work
item is the proposed boundary; an approved equivalent must preserve the same IDs and
unknown/duplicate behavior. Neither the inspected registry nor Government manifest
declares that resolution route. Lost wake-ups require bounded durable retry or authorized
reconciliation; local method existence is not delivery evidence.

Current pre-approval recheck observes a revoke that has reached Moderation before its
response. It cannot see a revoke after that response and before local approval commit.
[CurrentModerationObservationOwnerTest::test_lock_delay_expires_held_observation_and_post_response_revoke_has_the_adopted_race](../../../../modules/government/Government/tests/Feature/Vetting/CurrentModerationObservationOwnerTest.php#L244)
explicitly permits approval in that latter window; subsequent current admission denies.
This is test source inspected here, not a new execution or a claim of instantaneous revoke.

After Government approval, no inspected Moderation event subscriber proves automatic
withdrawal of the verification, appointed membership or Files effects. M7 must decide
the consequences, authority and durable delivery/recovery for a later correction/revoke.
Until then, record this as an implementation/qualification blocker; do not promise an
automatic sanction, undo Files custody, or claim H02 end-to-end revoke closure.

## 8. Missing owner inputs and return conditions

These are blockers for dependent implementation/production admission, not invented
policy and not a request to widen this documentation write set.

| Input | Accountable owners and exact required artifact | Closed dependent behavior until supplied |
|:--|:--|:--|
| M0 — actual prerequisite evidence | Coordinator: candidate-bound native I19 register/check receipts, the confirmed retained F08-rest/H02 gap and exact implementation scope/authority. Source reconciliation alone is not native acceptance. | Dispatch/registration of dependent I21 implementation; no plan-status change here. |
| M1 — document reviewer policy and issuer | Product/Trust-Safety + Moderation, with Identity for any approved grant source: named grant issuer and real provider, document/object/tenant/action scope, assignment and conflict-of-interest rules, grant/withdrawal history and versions. Explicit decision on who may read, decide, correct, revoke, inspect history and reconcile. | Every positive human-review admission. Platform admin, club vetting, privacy review and Government reviewer grants cannot stand in. |
| M2 — trusted human producer and authority protocol | Moderation + Identity and the chosen ingress owner: adopted interactive carrier, session/CSRF and allowlist boundary, ephemeral moderation-audience delivery, current proof/permission observations, expiry/freshness/lock limits, request/status/replay schemas and compatibility, accepted residual race. A narrow Identity session adapter is a proposal only; exact route and policy need adoption. | Human command/status ingress and any new schema/provider/relay. Existing D1/A stays bounded to Government/Files. |
| M3 — permitted held-content disclosure | Moderation + Privacy/Product and Files when bytes are involved: exact no-Report/Report read protocol, allowed fields/version/hash/purpose/audience, minors/subject restrictions, pre-disclosure audit and retention/hold/erasure policy. | Queue discovery or content disclosure for this H02 reviewer, even with a decision grant. |
| M4 — current object binding and Government delivery | Government + Moderation: authoritative current `V/B/H/R/Q` observation protocol; decision-reference/kind visibility requirements; resolution fact and authenticated transport, consumer/outbox/inbox registrations, retry/status/ACK and missed-delivery recovery. | Claim of a real human producer → current Government continuation. No guessed reuse of the Files-only callback or event subscription. |
| M5 — durable history and data policy | Moderation + Product/Privacy/audit owner: permanent decision versus body retention, bounded reason schema, correction history, legal purpose, holds/erasure, unresolved custody and retry/audit retention periods. | New sensitive persistence or automatic expiry/purge. Seven-day wire custody is insufficient approval. |
| M6 — correction, withdrawal and recovery authority | Moderation + Product/Trust-Safety/Identity: permissible correction/reconsideration/revoke transitions, issuer independence, earlier-decision validity after grant loss, current authorized history access and a bounded recovery actor/purpose after original authority disappears. | Corrections, automatic reconsideration or unattended reconciliation that requires new authority; preserve existing custody without new disclosure. |
| M7 — Government revoke consequences | Government + Moderation/Product, coordinating Files/Contingent only for affected existing effects: pre/post-approval revoke/correction policy, disposition of verification/membership, legitimate delivery/worker authority and compensating/review actions; acceptance of residual race. | End-to-end revoke/withdrawal closure. No automatic membership sanction, approval rollback or Files release is inferred. |

Accepted artifacts must identify approver, version/date, exact scope, actual producer
and applicable source/receipt. A fixture, config flag, a list of roles or silence cannot
close these inputs. The design can be reviewed with them missing; implementation and
production authority cannot be registered as delivered from this document.

## 9. Executable dependent negative and recovery scenarios

Selected owners/consumers before checks: Moderation human decision/admission/read/audit;
Identity current principal and approved permission source; Government current observation
and continuation. No unrelated school-report, financial, package, full/image/release,
model, upload or scan campaign is selected.

**Future harness preconditions, not current evidence:** after M0–M7 adoption, create one
real Government verification `V` and committed prescreen hold with actual `T`, observed
verdict revision `E`, canonical reviewer `A`, and one stable command `D`. Log only IDs,
hashes, counts and redaction booleans. Test authority must be either the real adopted
issuer or a fixture explicitly labelled synthetic H02 permission; only the former can
qualify production authority. Synthetic content, grants, policy and transport faults
must be named separately. Each row starts from a fresh isolated fixture unless it
explicitly says replay. Use actual separate owner apps/runtime LOGINs and guarded PG16
for SQL, tenant, locks, atomicity, outbox/inbox and process-restart assertions.

`human_decide`, `decision_status`, `deliver` and `correct/revoke` below name future harness
actions against the adopted entrypoints, not commands/endpoints that exist today.
For a denied new decision, assert zero new decision, decision-success audit,
resolution-outbox or command-success rows, unchanged held/verdict revisions and no Government membership.
A policy-approved denial audit may exist; it must contain no protected body or secrets.

| ID | Arrange and execute | Required observable assertions |
|:--|:--|:--|
| H02-T01 | Real held `T`; `A` has current exact read/decide permissions. `human_decide(D,T,allow)`; restart both owners; `deliver` and current-read. Repeat on a fresh hold with reject and nonempty reason. | One immutable human decision and atomic audit/outbox/outcome; queue resolved; verdict revision `E+1`, correct disposition, same `R/Q/B/H`; allow → Government `in_review`, reject → `changes_requested`; no documentary approval/membership merely from resolution. |
| H02-T02 | Omit credential; use government/files audience; expire it exactly at now; revoke session or advance principal/session revision; block/delete/merge account; supply a different actor ID. | Deny before sensitive read/admission/effect; no fallback to payload actor or machine bearer. Identity outage yields unavailable, no fabricated answered denial/allow. |
| H02-T03 | Use valid principal with only platform-admin, Government reviewer, school teacher, club-vetting or privacy permission; then absent/withdrawn/foreign-object/foreign-tenant H02 assignment. Finally remove the real provider. | Every substituted grant fails H02 authorization; provider absence remains unavailable. No content read, human decision or replay receipt disclosure. A synthetic positive grant is labelled as a fixture. |
| H02-T04 | Keep decision permission but remove content-read permission; pass `Q` as a Report case, swap actual `C`, expire allowed snapshot TTL or fail the pre-read audit. | No held body or Files bytes disclosed and no actor/body leak in errors/logs. A valid Report read on another case cannot authorize H02. |
| H02-T05 | Mutate one expectation at a time: `V`, `B`, `H`, `R`, `Q`, `C` including null, tenant/scope, `P`, `E`. Remove matching verdict; leave only a held queue row. | Conflict/deny; no queue-only success, cross-object decision, silent null-case fill or stale completion. Original rows/history remain byte-identical except allowed denial audit. |
| H02-T06 | Resubmit Government basis after capturing `T`, once before and once during owner observation; do not report the new basis to Moderation in one case. Deliver the old resolution after the new hold. | Government never approves/resumes the changed basis from old `R/Q/B`; new request/hash/hold stays distinct. Moderation's known-current result is not treated as global currentness. |
| H02-T07 | Submit unknown/hold/empty choice, reject without reason, injected `original_body`/replacement text or a “latest” file ref. | Invalid human command, no terminal decision or body rewrite; an editorial correction requires a new owner revision. Mapping-query output cannot satisfy any durable-decision assertion. |
| H02-T08 | Commit `D`, drop the successful reply, kill worker, start a fresh process and call `decision_status(D)` then compatible replay with a renewed same-account credential. | Same decision/receipt/input hash; exactly one revision advance/audit/outbox/outcome, no second provider/prescreen dispatch. History and current applicability are separate. |
| H02-T09 | Replay `D` with opposite choice, changed note/body/tuple/operation, another actor or another caller. Concurrently submit two different command IDs for the same `T/E`. | Original admission never reassigned; mismatches deny/conflict. Exactly one initial decision wins across both IDs; loser cannot overwrite it or produce another completion event. |
| H02-T10 | Pause after observations; concurrently run automated rescreen (including request rebinding), human completion, correction or revoke. Release at the final local lock. | Expected revision and complete tuple fence stale writers. Automated result remains `automated`, never a human attestation from `actorId=null`; no mixed queue/verdict commit or duplicate history. |
| H02-T11 | Inject failure after each local write: decision, held update, verdict, audit, outbox and outcome. Retry same `D`; separately kill before/after final commit. | Every rollback has zero partial success effects; precommit admission, if any, stays immutable. Known commit survives restart; retries produce one complete result with no orphan audit/event/receipt. |
| H02-T12 | Hold independent PostgreSQL lock beyond approved observation or credential deadline; set an ambient caller transaction; monitor outbound HTTP during locks/retry closures. | Refuse/rollback before effect; zero owner HTTP inside SQL. Retry refreshes observations outside SQL with same identity; no stale authority cached across workers. |
| H02-T13 | Withdraw grant or revoke principal before final refresh, then after a committed decision but before replay/status/content read. Make issuer unavailable during recovery. | First case denies new effect. Later cases deny new disclosure/replay without erasing committed custody or granting service-only access. Recovery actor positive is allowed only by explicit M6 policy and cannot change original author/input. |
| H02-T14 | Tamper resolution hint to allow while current owner is held/rejected; corrupt current `prescreen_id`, held ID, revision, complete/current/status/policy metadata; interrupt status HTTP. | Government rereads the owner and preserves its fail-closed guards; hint verdict/reasons never authorize. Held/incomplete/noncurrent/outage creates no approval or membership. |
| H02-T15 | Commit Moderation decision, lose resolution delivery/ACK; restart sender/consumer; deliver duplicate, reordered and old-basis signals. Inject failure before Government inbox/transition commit. | One durable Government transition for the current binding, no human-command redispatch. Inbox/effects commit together; failed consumption is retried with original IDs; old-basis signal cannot alter the new case. |
| H02-T16 | With separately approved permission, correct/revoke the allowed decision at exact revision; replay same command; submit stale/conflicting correction and unauthorized revoke. | Append predecessor-linked history, never edit original decision; one revision/event per accepted command; current verdict negative/noncurrent on revoke. Missing M6 blocks the action rather than substituting sanctions permission. |
| H02-T17 | Revoke before Government final status response; then revoke immediately after the response and before approval commit. Repeat after approved membership exists. | First case denies approval. Second records the known residual race, without asserting impossible remote fencing. Post-approval case follows only adopted M7 consequences; until adopted it is blocked, never declared auto-withdrawn. |
| H02-T18 | Exercise approved retention/hold/erasure boundaries with a committed decision, unresolved command and lost delivery; try a destructive downgrade. Use in-memory sentinel credentials/body through success, failures and replay. | Preserve required history/custody and approved erasure distinctions; no unresolved automatic purge. Sentinels absent from durable receipts/audit/outbox/jobs/logs/traces/evidence; record only booleans. No numeric retention or correction policy is invented by the test. |

Nearest existing evidence sources (read, **not run in this delivery**):

| Test file | What it can establish when actually executed; remaining boundary |
|:--|:--|
| [HeldQueueTest](../../../../modules/moderation/Moderation/tests/Feature/HeldQueueTest.php#L82) | Local manual-resolution case uses `actorId=null`; queue behavior, no human ingress or rights proof. |
| [CurrentPrescreenVerdictTest](../../../../modules/moderation/Moderation/tests/Feature/CurrentPrescreenVerdictTest.php#L20) | Owner persistence/current policy/revision/revoke, with explicit disabled-provider and trusted-human fixtures. |
| [ModerationCommandRuntimeTest](../../../../modules/moderation/Moderation/tests/Feature/Boundary/ModerationCommandRuntimeTest.php#L26) | Existing command recovery/replay/auth failure patterns on actual Moderation/Identity; moderator/Commerce/AI facts remain named fixtures. No H02 human command is thereby tested. |
| [CurrentModerationObservationOwnerTest](../../../../modules/government/Government/tests/Feature/Vetting/CurrentModerationObservationOwnerTest.php#L36) | Real hold/status and current Government guards, forged hints, changed basis, outage, lock/freshness and post-response race; completion is an explicit producer fixture. |

`HeldReviewHumanDecisionTest` is not present in the inspected Moderation/Government
test paths. Its name is a **future selector**, not coverage or a PASS. After adopting
the missing inputs and authorizing the owning paths, implement H02-T01–T18 there and
in the affected Identity/Government tests, register them in the active ledger before
discovery, then execute scoped application/integration tuples. For multiple tuples,
use sequential `tools/bin/suite --batch <run-owned-tuples.json>`; example tuple selection:

```json
[
  {"service":"moderation","module":"Moderation","suite":"application","filter":"HeldReviewHumanDecisionTest"},
  {"service":"government","module":"Government","suite":"application","filter":"CurrentModerationObservationOwnerTest"}
]
```

Identity admission tests and any separate integration contour must be chosen by the
actual implemented boundary, not fabricated here. Capture actual commands, exit codes,
selected/discovered tests, assertions, source/candidate hashes, exclusions, raw failures
and successful recovery receipts. Zero/no-tests is failure. Fixtures qualify only their
explicit synthetic protocol/data cases; production principal/policy/provider and
cross-owner human delivery require separate genuine evidence. Unchanged GREEN tests
are not rerun without an affected regression.

## 10. Manual V2 worksheet and source provenance

For this documentation-only candidate, [Test Strategy](../../Test_Strategy.md) selects
structure/link checks and source reconciliation, with no runtime suite. Required
AGENTS.md, START-HERE.md, current brief, owner contexts and adopted contracts were read.
Only explicitly named legacy Markdown plans were read through the existing symlink in
directories without `plan.json`; no native plan JSON/view or plan state was read/changed.

V2 observations: §1 preserves exact H02/F08-rest and unverified native receipt boundaries;
§2 reconciles actual local versus wire behavior and D1/A limits; §§3–7 specify proposed
authority, exact binding, durability, audit, replay/correction/revoke and Government
recovery without presenting them as runtime; §8 names every missing owner/approval;
§9 provides positive, negative, concurrency and recovery inputs with measurable
assertions. These observations support **design V2 only**. No runtime check, production
permission, I21 implementation, independent review or parent outcome is claimed passed.
V1 is withheld for the conductor; mandatory independent AGY Argon 4 reviewer admission,
review and native registration remain the coordinator/conductor's responsibility.

SHA-256 source anchors observed before drafting (all at the source HEAD above). The
coordinator can bind the final document hash to its native candidate without changing
these source hashes or earlier evidence prefixes:

| Source | SHA-256 |
|:--|:--|
| I19 reconciliation | `266135e071510f14648c9071e8e309363e884b0a4555efa793f3ba7598501d18` |
| Government reviewer admission design | `07f871c6b05f7713148caa73a8a0d5193cc5bd26727a8650baae5da64dec8ebf` |
| Moderation ResolveHeldContent | `1e89761684d9ff6fb3b32d4e8f661d3de84860bcf54fae75e6332cfb5b3ecbf0` |
| Moderation PrescreenDecisions | `9620b59679a3b88349bf3497fd15f4e61558290aa00242fef38b4c4cdffa6d1d` |
| ModerationHandlers | `7f217dcb20acd2471e108c91cc6be3817d3a59fdb4e53554580bc9028102a104` |
| Identity ValidateActorCredential | `9c35dd7bfd4c085189614660064244131710c245f17542c18bd5d72c75ec7e13` |
| Identity UnavailablePlatformModerationReader | `8c3fa1756aa2359ad3dc9206425ae73748421e8820504c870f40493439004ee2` |
| Government HttpPrescreenPort | `f917e6eef7f380b7125a9b7d3371d48d4596011c0f99275eb74914c51cd8d803` |
| MinistryVettingProcessHandler | `f1fcf6816bb11061e9094f465a58ee85db91c4be516d8572644ae48eff793425` |
| Moderation HTTP operations | `e85a6a6c331501546ff4822d6b58fd6836375db2f1152c555b353a7f784e000e` |
| Government service manifest | `7ba19853f8c1da4c287b8c492c5c4d204fe6d8ae3515ace90d7454bb600601ee` |
| Government CurrentModerationObservationOwnerTest | `359ab6e0d5b9e1067fb50f68fb7e525edcafa39bb80743128d99f6dcb9f51eda` |
