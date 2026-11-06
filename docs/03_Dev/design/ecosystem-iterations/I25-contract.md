# I25 prerequisite — public school-card authority and source contract

Date: 2026-11-06. ECOSYSTEM-EVOLUTION, retained HYBRID §12 / I19 H12
(`C6.1-1–C6.1-4`). Source checkout HEAD:
`0394b11d2dbf77fdae8862b1ed14507f27efd407`. Design/source reconciliation only.
**No public authority grant, installed public-card API, implementation acceptance,
deployment, delivery completion or disclosure is established by this document.**

The execution-input authorizes this `I25-contract.md` artifact. The
[iteration brief](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/briefs/I25.md)
names `I25.md` for design output; this prerequisite uses the explicit write-set path
without creating an alias or changing that brief. Its implementation selector remains
a future obligation. [Remaining §12](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/remaining.md),
[delivery contract](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/delivery-packets.md)
and [I19 H12](I19.md#h12--explicitly-approved-public-school-card) retain their DoD.
Coordinator owns dependency receipts, native reviewer admission, acceptance, plan
recording and commits under the [orchestration contract](../../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/orchestration/README.md).

## 1. Adopted decisions and evidence boundary

[Showcase Public Facts Design](../../Showcase_Public_Facts_Design.md), O1–O4,
was adopted by the owner on 2026-10-17. Its recorded adopted-version hash is
`059a0276c011e88b9eaf61f45224f987453ef0c5c2c919e8441d17bcf0d2b5c4`
(Git `0d93cffe`); the current document hash is recorded in §9 separately.
[Product Followup](../../Product_Followup_Brief.md#явно-разрешённая-публичная-карточка-школы)
and I19 preserve these decisions. No reapproval of those constraints is requested.

| Adopted | Binding requirement | Still missing from the inspected implementation |
|:--|:--|:--|
| O1 | SchoolOrg owns `school_card`; approved institutional `display_name` only, separate stable opaque `public_ref` with private school binding. | Explicit approval/material storage, public identity and dedicated permitted-fact producer. A private school name is not this fact. |
| O2 | Human school-admin publication, exact material/revision approval, active school, current authority at commit; durable revisions, withdrawal, tombstones and audit/outbox. Deactivation withdraws; initiator role loss alone does not withdraw an institutional fact. | Public-card semantic permissions, acting-principal consumer, authority/revocation fence and autonomous withdrawal binding. |
| O3 | Closed reference-only event/read protocol, whole-envelope rejection, recipient registration and explicit historical cutover. | Owner schemas/operations, producer/recipient bindings, catalog inventory and qualified delivery mapping. |
| O4 | Fresh owner validation on every render, fail closed, fact expiry at most 300 seconds, bounded snapshot/changes (100 entries/page), durable deny barrier and recovery. | Actual owner journal, clock/cursor/fence inputs, recipient storage, current-render and rebuild implementations. |

The prerequisites in §7 block **dependent implementation/production admission**.
Enumerating them completes this design assignment; it does not supply them. H12
remains `implementation-gap`. This document neither closes T.2/report authority
nor any other HYBRID/TARGET-ARCH outcome.

## 2. Actual owner source and current admission

References below identify inspected source, not installed configuration or runtime
qualification. Service authentication, actor authentication, School authorization
and approval of exact public material are four separate checks.

| Owner / inspected definition | Actual observation and consequence |
|:--|:--|
| SchoolOrg [School model](../../../../modules/school/SchoolOrg/src/Domain/Models/School.php), [SchoolData](../../../../modules/school/SchoolOrg/src/Contracts/SchoolData.php) | Model contains `name`, address, contacts, settings, `public_slug`, active status and private IDs. DTO contains `id,timezone,isActive,countryId,regionId`, without name, approved display value or publication approval. Neither may be serialized as a public envelope. |
| Contingent [SchoolMembershipEloquentReader.inSchool](../../../../modules/school/Contingent/src/Infrastructure/SchoolMembershipEloquentReader.php) | Explicit tenant check; active staff rows supply positions, including `admin`. SchoolOrg must use local Contracts, without copying Contingent SQL into the card writer. Membership facts do not authenticate the acting human. |
| SchoolOrg [MembershipRoleSource.roles](../../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/MembershipRoleSource.php), [MembershipPermissionReader.roleFor](../../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/MembershipPermissionReader.php) | Current positions map to distinct roles; `admin` maps to `school-admin`. Missing school or non-`app.*` permission denies. A returned granting role answers an exact permission query; it does not approve a card or prove a principal. |
| SchoolOrg [SchoolAdminRole.permissions](../../../../modules/school/SchoolOrg/src/Infrastructure/Authorization/SchoolAdminRole.php) | Exactly five permissions: `app.contingent.documents.read`, `app.contingent.vetting.review`, `app.contingent.transfer.manage`, `app.contingent.transfer.complete`, `app.contingent.transfer.notify`. None grants public-card publication or withdrawal. No wildcard or reuse of these permissions supplies that grant. |
| SchoolOrg [SchoolPermissionReader](../../../../modules/school/SchoolOrg/src/Contracts/SchoolPermissionReader.php), [provider register](../../../../modules/school/SchoolOrg/src/SchoolOrgServiceProvider.php) | Public local contract aliases the existing guarded membership reader through `school.identity_account_validation`. This capability is available metadata, not card authority. |
| Contingent [ActorContextHandlers.resolve](../../../../modules/school/Contingent/src/Presentation/Internal/ActorContextHandlers.php) | Reads the requested `actor_id`, explicit school, memberships, positions, verified-staff facts and permission roles. `decision_version` hashes facts/latest update, not a principal proof, public approval or atomic effect fence. |
| Identity [exchange](../../../../modules/identity/Identity/src/Application/Principals/ExchangeActorCredential.php), [SchoolCredentialPolicy](../../../../modules/identity/Identity/src/Application/Principals/SchoolCredentialPolicy.php), [validate](../../../../modules/identity/Identity/src/Application/Principals/ValidateActorCredential.php) | Supports opaque audience-bound current session proof and school-source permission ceilings as detailed in §3. It has no public-card operation grant. |
| Identity [PrincipalHandlers](../../../../modules/identity/Identity/src/Presentation/Internal/PrincipalHandlers.php), [HTTP School permission reader](../../../../modules/identity/Identity/src/Infrastructure/Clients/School/HttpSchoolPermissionReader.php) | Exchange uses a live login session and refuses forwarded actor credentials. Validate distinguishes forbidden from unavailable. School permission adapter verifies actor/school/requested permission/decision version; it does not turn the requested actor into the caller. |
| SchoolOrg [IdentityPrincipals](../../../../modules/school/SchoolOrg/src/Infrastructure/Clients/Identity/IdentityPrincipals.php) | Existing batched `identity.principal.resolve` obtains account facts by ID, with request-local prefetch/cache and HTTP refusal under transactions. Asking about an account does not authenticate as it; this is not a public-card `principals.validate` consumer. |
| [School operations](../../../../contracts/school/http/v1/operations.json), [routes](../../../../modules/school/SchoolOrg/routes.php), [events registry](../../../../modules/school/SchoolOrg/resources/events-registry.json) | Actor-context and other School routes exist; no `school.public_card.read/snapshot/changes` or `schoolorg.public_card.*` definitions were found here. The registry's existing jurisdiction consumer is unrelated. |
| [School service declaration](../../../../apps/school/service.json), [Public declaration](../../../../apps/public/service.json), [Showcase registry](../../../../modules/public/Showcase/resources/events-registry.json) | School does not declare public-card provides or consumption of `identity.principals.validate`. Public consumes no events or School public-card reads; Showcase handlers are empty. No `showcase.public_card.apply` is registered. |
| Showcase [provider](../../../../modules/public/Showcase/src/ShowcaseServiceProvider.php), [HttpPublicPosts](../../../../modules/public/Showcase/src/Infrastructure/Clients/Community/HttpPublicPosts.php) | Configured Community public-post and School membership/enrollment HTTP adapters exist. The older adopted design's observation that Community adapters are unavailable is stale for this checkout. These adapters implement other protocols and confer no school-card grant. |
| Showcase [route](../../../../modules/public/Showcase/routes.php), [RequirePrivateSiteLookup](../../../../modules/public/Showcase/src/Http/Middleware/RequirePrivateSiteLookup.php), [PublicSiteController.show](../../../../modules/public/Showcase/src/Http/Controllers/PublicSiteController.php) | Existing site/page/news rendering is gated by `public.showcase.private_site_lookup`; the inspected capability is unavailable, as is `public.business`. No adopted card current-read barrier is present. No activation is implied. |
| [Public operations](../../../../contracts/public/http/v1/operations.json), [generic projection response](../../../../contracts/public/http/v1/projections.read.response.schema.json) | `public.projections.read` is draft; its projection `data` is an open object. It cannot substitute for the exact card whitelist or confer anonymous disclosure permission. |

This reading preserves [SchoolOrg](../../../../modules/school/SchoolOrg/CONTEXT.md),
[Identity](../../../../modules/identity/Identity/CONTEXT.md) and
[Showcase](../../../../modules/public/Showcase/CONTEXT.md) ownership.
[AiCore proposal confirmation](../../../../modules/ai/AiCore/CONTEXT.md#proposal-boundary)
and [trusted-envelope rules](../21_AI_ECOSYSTEM_STATE_CONTRACTS.md#минимальный-доверенный-envelope)
do not authorize a domain publication. The [teacher journey](../22_TEXT_TEACHER_JOURNEY.md#аутентификация-браузера-и-доверенная-граница)
and [I05 Identity reconciliation](I05.md#actual-identity-protocol-and-the-missing-report-consumer)
show reusable identity proof, without supplying this School consumer or permission.

## 3. Bounded school-admin principal/object permission

**Adopted authorization requirement:** SchoolOrg must authenticate the actual human,
resolve the explicit school and private card binding, require current school-admin
publication authority, and bind approval to the exact institutional text and owner
card revision. A role label, body `actor_id`, UUID, service bearer, roster/report
grant, AI decision or fabricated positive admission is insufficient.

Existing supported Identity paths, before any protected source IO:

1. An unscoped session credential for audience `school` is exchanged from the
   current Identity login session. Validation requests `audience=school` without
   `school_id` or `operation`. The result proves current account/session/principal
   only; a context-free result need not contain `credential_type`. SchoolOrg must
   separately authorize the exact school, action and object with current owner facts.
2. Alternatively, existing scoped school-source issuance requires `audience=school`,
   exact `school_id` and a nonempty list of semantic permissions that School currently
   grants. It stores `operations=[]`. Validation must supply that school and omit
   `operation`; it returns `credential_type=school_source`, matching school and null
   operation. Every stored permission is rechecked. Omission of scope fails; it does
   not downgrade a scoped credential into unscoped proof. This route still needs
   an approved card permission and exact owner object/material checks.

Both paths check credential expiry/revocation, live Identity session audience/account/
revision and active, canonical, unmerged, unblocked, unerased principal revision.
Scoped validation rereads credential/session/principal state after permission IO.
The existing [credential lifetime](../../../../modules/identity/Identity/src/Application/Sessions/IdentityAudience.php)
is **60 seconds**, capped by session expiry; this is distinct from O4's 300-second
maximum public-fact expiry. No credential, bearer or cookie enters durable approval,
command hashes, journal, intent, audit, outbox, logs or public data.

The [validation request schema](../../../../contracts/identity/http/v1/principals.validate.request.schema.json)
allows optional `operation` only for `ai.runs.request/read/decide` (with school ID).
Do not send an invented public-card operation in that field, relabel an AI credential
or use a constrained AI child as human approval. The
[response schema](../../../../contracts/identity/http/v1/principals.validate.response.schema.json)
provides identity facts, not a card/action/material grant. Which supported path the
actual School ingress composes remains an Identity/SchoolOrg input (M1); this document
does not create an ingress, delegation issuer or new permission identifier.
In particular, scoped validation rereads School permissions through Identity's
School HTTP adapter: naively invoking it from a School command produces a synchronous
School→Identity→School callback. The consumer must respect the existing owner-hop/
no-cycle contract. The supported unscoped identity-proof path with separate local
School authorization is a compatibility lead; no callback exemption is granted.

The dependent owner admission must bind all of the following:

| Binding | Required rule; no installed permission is asserted |
|:--|:--|
| Acting human | Current validated canonical account is the acting account. Refuse substituted actor IDs and delegated/AI/service-human substitution. No acting-as grant is supplied by O2. |
| Object | Explicit school tenant plus owner-verified private `school_id ↔ public_ref`; stable ref is never reassigned to another school or used as a credential. Active school is required for publication. |
| Action | Publication/replacement approval and withdrawal require their approved semantic permission mapping. Admin-only publication is adopted; director, teacher, homeroom, parent and student roles do not inherit it merely by being roles. O2's current authorized owner-actor withdrawal rule needs its concrete permission mapping too. |
| Material and revision | Human confirms exact NFC institutional `display_name`, absence of PII, target card and expected current revision. A changed name requires a new approval and greater public revision. Private `org_schools.name` updates never approve/publicize replacement text. |
| Replay/status | Stable owner operation and immutable non-secret actor/school/object/action/material/revision binding. Same input returns the retained outcome only after current disclosure authorization; changed input conflicts, another actor cannot adopt custody. Lost reply uses authorized same-operation status/reconciliation before another effect. |
| Commit/revoke | Remote Identity IO finishes outside SQL locks; SchoolOrg locks/rechecks local active school, card binding, approval/material and current local permission custody before atomic commit. A genuine protocol must also fence remote principal/session revocation. An earlier online allow, clock or fact hash alone does not establish that fence. Missing protocol stays unavailable (M2). |

Admission must precede sensitive reads, and current authorization is checked again
before approval/effect or disclosure of private approval/status. No positive cache
or stale IdentityPrincipals prefetch supplies this authority. Missing owner answer
is unavailable; answered denial is forbidden. Neither becomes a guest allow.
Human confirmation supplies institutional-content evidence; string validation alone
cannot prove that a name contains no personal information.

## 4. Exact adopted public envelope

These are adopted **design shapes**, not newly installed schemas. Preserve frozen
contracts through [owner-controlled compatibility](../../../../contracts/README.md#compatibility).
The generic shared [event](../../../../contracts/_shared/event.schema.json),
[command](../../../../contracts/_shared/command.schema.json) and
[success](../../../../contracts/_shared/success.schema.json) are foundations only;
their generic payloads do not enforce this whitelist. New card schemas must close
every object (`additionalProperties: false` or equivalent composed-schema closure).

| Surface | Exact permitted keys and binding |
|:--|:--|
| E1 | `event_id,name,version,producer,occurred_at,correlation_id,causation_id,scope,aggregate_id,revision,payload`. Event UUID v7; `producer=school`, `version=1`; name only `schoolorg.public_card.published` or `schoolorg.public_card.withdrawn`; `aggregate_id=public_ref`; revision integer `1..9007199254740991`, monotonic per card, distinct from ORM revision and observation time. |
| E1 scope | Exactly `type,owner,id,purpose`: `type=school`, `owner=school`, internal school UUID in `id`, `purpose=showcase.public_card`. Private routing context, never anonymous output. Authenticated committed origin and private binding must match. |
| E1 payload | Exactly `{"kind":"school_card"}`. No text, human identifier, source row, approval, consent/entitlement proof or token. |
| Owner read | `school.public_card.read`, POST `/internal/v1/public-card/read`; request exactly `operation_id,correlation_id,causation_id,actor_credential,scope,expected_revision,payload`. Payload exactly `public_ref` (UUID); expected revision required and positive. Scope as above; caller authenticated as `public` with the exact operation/purpose grant. `actor_credential=null` reads an already permitted fact; it does not authorize publication. |
| Published success | Exactly `operation_id,status,revision,data`, `status=done`, echoed operation ID and requested current revision. Data exactly `public_ref,state,expires_at,fields`, `state=published`; fields exactly `display_name`. Text is nonempty NFC plain text, 1..200 Unicode code points, without controls/HTML. Expiry binds the owner read and is at most 300 seconds (§6). |
| Withdrawn success | Same success keys, data exactly `public_ref,state`, `state=withdrawn`; current tombstone revision. No fields or expiry. A newer withdrawal may answer a request for an older publication. |
| Anonymous HTTP | Exactly `public_ref,display_name` from the current permitted fact. No school UUID/scope, operation/correlation, expiry, approval or identity evidence. |
| Snapshot/changes | Separate owner reads, design names `school.public_card.snapshot` / `.changes`; pages contain only `public_ref,revision,state` entries (at most 100) plus opaque bound recovery metadata (§6). No text/private rows. Exact remaining wire keys, paths, errors and retention/compatibility need M4/M6; they must not be guessed from the read request. |

Wrong caller/school binding is `forbidden`; unknown ref is `not_found` without
foreign-object disclosure. A newer **published** revision is `stale_revision`,
requiring a new current reference fact, never fallback to old text. Malformed
request is `invalid`; malformed owner reply is client `contract_violation` with
closed disclosure. None is a successful empty card approval.

Reject the **whole** envelope before projection or positive inbox/ACK. Do not
silently filter unknown keys. Negative mutations include `payload.display_name`,
an extra top-level key, `fields.student_id`, `fields.contact_email`, `fields.extra`,
`fields.about_student_id`, depicted IDs, marks, parent links, settings, ORM/class
discriminators, free blocks, media/URLs, nested text objects, unknown version/kind/
purpose/producer, and any `fields` in a withdrawn response. Rejected private bodies
must not be copied into technical logs or quarantine diagnostics.

The card is an institution-name object only. Social promotion still requires each
minor's current media-publication consent, public-copy prescreen and human staging;
hold/block cannot be bypassed. Content public export requires separate current
legal/age/licence/material/QA/prescreen/entitlement/capture approval. ParentLink,
social participation, report approval and internal Content `published` supply none
of those grants. A11/A12 stay outside this iteration.

## 5. Publish, withdraw, recipients and transaction custody

SchoolOrg owns private approval/binding, operation outcomes, card current state,
monotonic public revisions, public journal, audit and producer outbox. Showcase
owns only its permitted projection, recipient inbox/checkpoints, revision maxima,
deny barrier/tombstones and cache invalidation intents. No BFF/chassis business
writer, foreign SQL/ORM hydration or second transport is introduced.

1. After admitted human/current-authority preparation (§3), SchoolOrg locks its
   object and allocates the next card revision. Exact approval, current fact/public
   journal, operation outcome, audit and reference-only outbox commit together.
   Rollback leaves no publication/event. Same operation/material reuses the outcome;
   changed input conflicts. HTTP does not run under the transaction/lock.
2. Withdrawal first commits owner tombstone/current denial and reference-only
   event atomically; reads cease returning fields. School deactivation triggers
   autonomous owner withdrawal without an invented human. Its local lifecycle and
   read-denial binding must prevent inactive-school disclosure even while delivery
   is pending. Original initiator role loss denies their later actions, without
   autonomously revoking the institutional card. Rename/replacement needs fresh
   exact approval; interim visibility of the old approved name needs M3.
3. Before the first publication, register actual producer definitions/schemas,
   `showcase.public_card.apply`, local handler, provides/consumes, exact caller/
   purpose grants and recipient catalog. Service permissions admit calls/delivery;
   they never replace human publication approval. Publication receipt is not
   recipient completion. [KB Withdrawal](../../KB_Withdrawal.md) records that
   recipients are pinned on first catalog publication: `regconsumer` registers
   identity, without historical enrollment/backfill. M7 must identify the actual
   target inventory and any old empty catalog before a historical claim/cutover.
4. Use existing B at-least-once delivery, authenticated producer/origin and lease/
   fence. Validate exact card envelope/binding. A publish needs a fresh owner read
   outside delivery/SQL locks, then fenced local revision comparison and atomic
   projection or durable preparation intent + inbox + ACK. Deferred ACK proves
   custody of work only; no public serving until owner validation and guarded
   apply complete. Withdrawal installs the authenticated deny/tombstone without
   waiting for an owner HTTP read. Errors retain retry/quarantine/recovery, with
   no positive card effect. The concrete split protocol is missing (M5).
5. Local maxima/deny state survive restart and cache loss. Late publish r1 or late
   HTTP r1 cannot undo withdrawn r2; identical duplicate is a no-op; a conflicting
   same-revision state/content closes serving and quarantines the conflict. Only
   newly approved r3 can republish the same stable ref. Projection text is removed
   from serving caches on withdrawal. Cache entries bind revision/generation;
   failed invalidation cannot bypass durable denial or current reads.

### Existing delivery mechanisms are insufficient by themselves

| Inspected seam | Existing behavior | Required owner resolution before implementation admission |
|:--|:--|:--|
| [OutboxWriter.append](../../../../packages/outbox/src/OutboxWriter.php) | Requires a domain transaction, explicit scope and supports `RevisionedEvent` aggregate/revision columns. | Card writer must preserve atomic approval/journal/outbox and the adopted E1 mapping, rather than infer approval from an outbox row. |
| [Relay.runHandler](../../../../packages/outbox/src/Relay.php), [EventEnvelopeData](../../../../packages/kernel/src/Events/EventEnvelopeData.php) | Delivery rows have aggregate ID/revision, but the dispatched DTO contains neither. It also is not the full adopted E1 shape. | Delivery/School/Public owners must approve a mapping preserving authenticated origin, scope/purpose, stable ref, revision and closed payload. Do not add text/IDs to payload to work around dropped metadata. Shared package changes are outside this write set. |
| [FencedConsumer.apply](../../../../packages/outbox/src/FencedConsumer.php) | Locks delivery and invokes handler inside its transaction. Gap revisions are released before handler; revisions at/below cursor are ACKed stale before handler. | A direct handler HTTP call violates O3. A naive handler also cannot see out-of-order withdrawal or detect conflicting same-revision facts already short-circuited as stale. M5 must specify prompt deny installation despite gaps and conflict detection, preserving B custody. |
| [RecordsIntent](../../../../packages/outbox/src/RecordsIntent.php), [IntentWorker.run](../../../../packages/outbox/src/IntentWorker.php) | Deferred work can be recorded with inbox/ACK; external work runs afterward. Generic worker has pending/submitting/confirmed/uncertain states. | This is a reusable seam, not a complete card protocol: define validated-input custody, apply fence/generation, crash/lost-reply/uncertain recovery and distinction between deferred ACK and completed projection. Never ACK discarded unknown/invalid public material as applied. |

No delivery metadata is treated as publication authority merely because it exists
in SQL. The mapping must also respect the reference-only no-human-data wire and
avoid logging a private body. Missing mapping is an implementation prerequisite,
not permission to change kernel/outbox here.

## 6. Current rendering, expiry and recovery

Every anonymous render requires a new authenticated owner read for the exact local
card revision. Owner must confirm the current permitted fact, active school and
binding; denial, outage, timeout, wrong scope/ref/operation/revision, pending or
malformed response hides the card. Historical cached text is never fallback.
At response use, `now >= expires_at` denies even if an intermediary cached the
reply. Maximum expiry is 300 seconds from owner read, with exact trusted clock/
skew binding still required (M6). Cache storage and observation time confer no
authority and do not renew expiry.

This establishes permission **at owner read**, with the adopted residual race for
withdrawal after that response. It promises neither zero-lag remote revocation
nor a 300-second positive-cache serving licence. Any eventual-only replacement
of the every-render barrier requires a separate owner decision.

Rebuild uses the owner's public journal, never private School SQL:

1. Obtain a consistent snapshot generation/fence and bound opaque cursor. Pages
   contain at most 100 `public_ref,revision,state` entries; text is obtained only
   through the exact owner read. Cursor binds school, authenticated caller and
   generation; timestamp/offset or a ref alone is not a valid cursor.
2. Build a new Showcase generation, durably recording page checkpoints and
   maxima/tombstones. Catch up through ordered changes after the snapshot fence,
   including withdrawals. Apply live withdrawals to the common deny barrier and
   the rebuilding generation. Empty/current rows do not prove historical coverage.
3. Switch generations atomically only at the agreed journal catch-up fence. A
   partial/missing/lagging journal is not complete. Cursor expiry requires a new
   snapshot, not a fabricated successful end. Crash resumes the last committed
   checkpoint or restarts from a fresh snapshot; it does not reset tombstones.
4. The previous compatible generation may serve only through the same current-read/
   expiry/deny barrier. Image rollback must retain inbox, maxima and tombstones;
   an incompatible image cannot serve. No automatic tombstone purge is adopted.
   Private approval/audit retention is a separate unapproved policy (M3).

## 7. Missing owner inputs and return conditions

These are concrete absent inputs, **not new approvals of already adopted O1–O4**.
No fixture, JSON gate name, old receipt or this document supplies production truth.
Names below are local requirement IDs, not new API/permission names.

| ID / classification | Accountable owner(s) | Required input / evidence before dependent admission |
|:--|:--|:--|
| M1 — principal/permission contract; missing policy mapping and consumer | Identity + SchoolOrg, with school product authority | Approved exact card semantic permission identifiers and action mapping for admin-only publication/replacement and current authorized withdrawal; actual login/exchange/validate consumer entry using a supported path in §3, without a synchronous School→Identity→School cycle; principal/self/object binding, authenticated caller grants, provides/consumes and positive/negative/revoked owner-bound evidence. Whether a distinct director role may act cannot be inferred from its name; widening publication beyond the adopted admin rule requires owner decision. |
| M2 — current-authority/commit fence; missing protocol | Identity + SchoolOrg/Contingent | Real remote session/principal revocation and local current membership/permission revision custody tied to the publication commit, with ordering/failure semantics and concurrent revoke tests. Online validation and `decision_version` alone are insufficient. Until supplied, deny/unavailable rather than invent a lock or grace window. |
| M3 — lifecycle/content/privacy details; missing policy inputs | SchoolOrg product owner + responsible privacy/policy owner (actual approver must be named) | Bound deactivation/autonomous-withdraw trigger and current read behavior; exact approval/human no-PII evidence procedure; interim disposition of the old approved name after a private rename pending approval; private approval/audit processing, access, retention, erasure/hold obligations. O2 already requires fresh approval for replacement, deactivation withdrawal and no auto-withdraw on initiator role loss; those are not open choices. |
| M4 — owner wire/storage; missing implementation inputs | SchoolOrg + Identity/Public contract owners | Closed new card schemas, owner operation/response/error bindings, actual approval/current/public-journal/tombstone storage and stable operation status/reconciliation contract; event definitions and routes. Preserve frozen existing contracts; new grants/schema/public interfaces require separately admitted owning work. |
| M5 — recipient/transport mapping; missing protocol | Outbox/kernel delivery owner + SchoolOrg + Showcase | Accepted E1→B→handler mapping preserving reference/revision/origin, validation before positive disposition, HTTP outside locks, deny despite revision gaps, detection of same-revision conflict despite stale fast path, fenced apply and durable deferred-work recovery. Prove rollback, retry, lease reclaim, late HTTP and crash at every custody boundary. |
| M6 — freshness/rebuild; missing operational contract | SchoolOrg journal owner + Showcase + operations | Concrete clock authority/skew/TTL binding within 300 seconds; exact snapshot/changes wire fields/paths/errors, cursor and journal retention, expiry/restart, consistent snapshot and catch-up fence, checkpoint/live-withdraw coordination and rollback compatibility. Preserve 100-entry maximum and durable non-purged tombstones; no arbitrary retention period is invented here. |
| M7 — recipients/historical coverage; missing owner inventory and cutover approval | Delivery/catalog owner + SchoolOrg + Public operations | Actual catalog version/required-recipient inventory, service permissions, initial registration proof, existing publications/tombstones and historical uncertainty; explicit approved forward enrollment/backfill/cutover if old catalog exists. New consumer registration alone cannot qualify history. A fresh empty target must be evidenced, not assumed. |
| M8 — runtime qualification; missing evidence | SchoolOrg + Identity + Showcase and delivery owners; coordinator admits scope | Actual tests/ledger entries for §8, guarded PG16 with separate runtime identities and real owner HTTP/delivery, command/result/assertion/hash receipts and exact exclusions. Proposed test selectors are absent in the inspected owner test trees. No runtime or production authority PASS is established. |

Implementation readiness requires the compound input
`approved_public_card_envelope_and_authority` to reference applicable adopted O1–O4
plus the actual M1–M7 inputs and admitted owner scope. I19 dependency acceptance
must be verified by the coordinator's native receipt; reading its document is not
that receipt. M8 then qualifies implemented behavior. Missing inputs stay closed;
this prerequisite does not authorize their implementation outside its write set.

## 8. Executable dependent negative and recovery scenarios

Affected future owners/consumers are SchoolOrg producer and local Contingent permission
source, Identity issuer/validator, Showcase HTTP/read/recipient and B delivery.
[Test Strategy](../../Test_Strategy.md) selects documentation checks for this change.
No application behavior changed, no new runtime tests were registered or run, and
unchanged GREEN suites were not repeated.

Existing inspected tests are reusable evidence leads, **not newly executed proof**:
[PrincipalProtocolTest](../../../../modules/identity/Identity/tests/Feature/PrincipalProtocolTest.php)
contains credential expiry/revoke/audience/permission-ceiling cases, with explicit
positive permission and constrained-child fixtures;
[SchoolPermissionContractAliasTest](../../../../modules/school/SchoolOrg/tests/Unit/SchoolPermissionContractAliasTest.php)
checks guarded alias/refusal;
[SchoolCoreAdaptersTest](../../../../modules/public/Showcase/tests/Application/SchoolCoreAdaptersTest.php)
uses wire doubles for current membership, foreign binding and failure;
[OwnerWireAdaptersTest](../../../../modules/public/Showcase/tests/Unit/OwnerWireAdaptersTest.php)
checks current Community posts and School enrollment mapping/configuration/replay.
None implements or qualifies the school-card producer/render/recipient contract.

The following are executable test specifications: each states setup, ordered trigger
and observable assertions. **All are NOT RUN as runtime scenarios here.** Before
execution, supply M1–M7, admit implementation scope, create meaningful owner tests
and register them in the active ledger before discovery. Real SQL/transaction/
authorization/delivery assertions require guarded PG16 and actual owner entrypoints;
name any synthetic authority/policy fixture explicitly and limit its claim.

| Case / adopted coverage | Setup and ordered trigger | Required assertions at the actual boundary |
|:--|:--|:--|
| N1 / A1 | Current legitimate admin, active S, separate ref P, institutional text T; approve/publish expected r0→r1 through admitted owner ingress, relay to registered recipient, anonymous render. | One approval/current/journal/outbox commit and recipient completion; every render performs current owner read; anonymous keys exactly P/T. No internal school ID, authority or private row appears. A fixture-backed allow proves only its declared component level. |
| N2 / A2 | Repeat publication as student/parent/AI/service bearer only, forged body actor, admin of S2, revoked session, expired credential at equality, inactive/merged principal or withdrawn staff permission; also supply each existing Contingent permission. | No approval/card/journal/outbox effect and no protected source disclosure. Correct forbidden versus unavailable outcomes; wrong audience/school denies. None of the five existing permissions grants publication. Restore legitimate authority explicitly for recovery, using the same operation where permitted. |
| N3 / A2,A6 | Pause after remote validation; revoke principal/session or local admin authority before commit. Attempt commit, then replay/status under revoked authority; separately simulate Identity outage. | M2 ordering denies an unadmitted commit and private result disclosure; no stale prefetch allow or HTTP under lock. Already committed institutional card survives initiator role loss; later human action still denies. No invented automatic publication rollback. |
| N4 / A3 | Inject each forbidden-key/type/version/kind/purpose/producer mutation in §4 into event or owner success, including withdrawn-with-fields, HTML/control/non-NFC/201-code-point text. | Whole input rejected/quarantined before positive card effect/ACK; no silent key stripping, text fallback or rejected private body in logs. Valid reply with wrong operation/ref/revision also fails closed. |
| N5 / A4 | Publish r1; withdraw r2; deliver delayed/duplicate r1 and a held HTTP r1 response after r2; fail cache delete; restart processes. | Durable r2 deny/max revision retained, projection text unservable, no r1 resurrection or second withdrawal effect; current read returns no fields. |
| N6 / A5 | Duplicate exact r2; send same revision with different state/content under a distinct event ID; race publish/withdraw; then obtain new legitimate approval and publish r3. | Exact duplicate no-op; conflict reaches detection despite transport stale fast path, quarantines and closes serving. Only fresh approved r3 restores display; stable P never reassigned. Serial revision custody and one effect per admitted operation. |
| N7 / A6 | Kill/rollback before producer commit and lose reply after commit; retry same operation, then changed material; crash recipient before/after intent, projection, inbox and ACK, expire/reclaim lease. | No half-publication, one committed producer effect, immutable replay outcome/conflict. Authorized status resolves unknown without a new blind publication. Effect/inbox/ACK roll back together or deferred custody remains recoverable; old fence cannot apply. No remote IO in delivery transaction. |
| N8 / A7 | Warm cache after r1; owner timeout/down/denial/malformed/pending reply; advance to exact expiry and beyond maximum; deactivate school before owner read, with withdrawal delivery delayed. | Every render hides fields; no cache licence or guessed expiry extension. Deactivation closes owner reads and emits durable withdrawal. Recovery requires new current valid response; post-last-read revoke remains the stated residual race. |
| N9 / A8 | Missing recipient at first catalog append or an explicitly named old empty catalog; subsequently register consumer and republish/replay. | No fake completion/history/backfill claim; inventory exposes pinned missing recipient. Only adopted cutover/enrollment/recovery with actual delivery receipts can qualify that history. |
| N10 / A4,A6,A9 | Deliver r2 withdrawal before unseen r1 (transport gap), pause publish HTTP, then apply a local newer tombstone or reclaim delivery lease. | M5 installs deny promptly despite gap; stale fence/late HTTP cannot overwrite it. Gap/retry/quarantine remains observable, without falsely claiming completed projection. |
| N11 / A9 | Start 100-entry snapshot pages at fence F; withdraw during rebuild; crash between pages, resume, expire cursor; lose journal segment or lag catch-up; attempt image rollback. | Committed checkpoints resume or expired cursor restarts snapshot; tombstones protect both generations. No generation switch until agreed fence; journal loss/partial pages never complete. Compatible rollback retains deny/inbox/maxima; incompatible image refuses serving. |
| N12 / A10 | Public runtime LOGIN attempts private School SQL/ORM/provider; call owner with foreign P/school, wrong caller/grant/purpose; try the enrollment route with card proof. | Actual SQL permission/provider denial and scoped HTTP denial, no foreign private-row hydration; card grant supplies no enrollment access. Owner/internal reply metadata never leaks anonymously. |
| N13 / O2 | Change private school name T→U without approval; lose original initiator role; then approve U as a current authorized admin. | U never appears before exact new approval; M3's adopted interim old-name disposition is asserted explicitly. Initiator role loss alone does not withdraw T. Replacement receives a greater public revision and new material evidence. |

After implementation, the brief's proposed selectors can bind these cases, for example:

```bash
tools/bin/suite school SchoolOrg unit --filter='PublicSchoolCardTest|SchoolCardWithdrawalTest'
tools/bin/suite school SchoolOrg application --filter='PublicSchoolCardTest|SchoolCardWithdrawalTest'
tools/bin/suite public Showcase application --filter='PublicSchoolCardTest|SchoolCardWithdrawalTest'
tools/bin/suite public Showcase integration --filter='PublicSchoolCardTest|SchoolCardWithdrawalTest'
```

These commands were **not run** and those new classes do not currently exist in
the inspected trees. Select real test names/tuples after implementation; empty/no-tests
is failure. Multiple tuples use one sequential `tools/bin/suite --batch` preparation,
with distinct run-owned resources, affected Identity/delivery scenarios and recorded
assertions/exclusions. No full/image/release/model/package campaign is admitted here.

## 9. Candidate-bound documentary evidence and V2

V2 is the manual reconciliation of adopted O1–O4 and I19 H12 with actual definitions
and admission source in §§2–5. The documentary result is: adopted constraints are
preserved; supported identity proof is distinguished from missing object permission/
commit fence; exact public shape, private-field rejection, recipient/current-read/
recovery obligations and owners/return conditions are explicit. §§7–8 make missing
policy/implementation inputs and executable dependent scenarios visible. This is
**design coverage only**, with no runtime scenario or authority qualification.

The following observed SHA-256 values bind the principal source comparisons to
the checkout HEAD above. They are current source identities, not old acceptance
receipts or proof of deployed state. Existing evidence/ledger prefixes and all
unrelated untracked audit work were preserved; initial tracked diff was empty.

| Source | Observed SHA-256 |
|:--|:--|
| `docs/03_Dev/Showcase_Public_Facts_Design.md` | `84e77c88ecb0fbafc31f01c767457ecc0e56192da85a10f872163e21639c1ee1` |
| `docs/03_Dev/design/ecosystem-iterations/I19.md` | `266135e071510f14648c9071e8e309363e884b0a4555efa793f3ba7598501d18` |
| `docs/03_Dev/design/ecosystem-iterations/I05.md` | `0e17df8759b79087696187d96de37fef36f4a92f4918fad063332d43bac1a42f` |
| `modules/school/SchoolOrg/src/Infrastructure/Authorization/SchoolAdminRole.php` | `622f8fbfa08555681686c39827d8d38688ae6ee1a775b3221800f759898a5e45` |
| `modules/school/Contingent/src/Presentation/Internal/ActorContextHandlers.php` | `96a62d01548ee11cd8571bfbdd2c07b8837fd3bf6bde12986e06ec8786f21341` |
| `modules/identity/Identity/src/Application/Principals/ExchangeActorCredential.php` | `40c2d4a74878b8443faaabd0a691d0ccbc547618eb74cf3d284f258a2b3b27d6` |
| `modules/identity/Identity/src/Application/Principals/ValidateActorCredential.php` | `9c35dd7bfd4c085189614660064244131710c245f17542c18bd5d72c75ec7e13` |
| `contracts/identity/http/v1/principals.validate.request.schema.json` | `61f368797879dd99bb79bde636cf7b813b646303e1fd7a0c37f60e1c67d689e2` |
| `modules/public/Showcase/src/ShowcaseServiceProvider.php` | `8b7309c068147f206c61be4c9799c3bc95f7ca951b1753101e55242584727f1b` |
| `contracts/school/http/v1/operations.json` | `8682eaa736a8c1570ec7cdd6e8da4c6644052dbb443d3762b7040a85c505f132` |
| `apps/school/service.json` | `817bfa0e46fabdc5f9e858d020bfaf322f66ccaa7e5e16aeba043142873a73bb` |
| `apps/public/service.json` | `b36cb1a5d8eaf4d22571f169c794a1c9e412f521f80ef0aa8f94a7e241464ec2` |
| `packages/outbox/src/FencedConsumer.php` | `dc42d86fab3c32b0d37cbf2c966769246f04bd9440c32a6d1e07e5710c7675cb` |
| `packages/outbox/src/Relay.php` | `2e1a26084b3c279fb1f8da5fdd29c3ab84a095ac2fe1ffb94c6475da940c112a` |
| `packages/kernel/src/Events/EventEnvelopeData.php` | `cbd5348fec92375cf71b5bbee45a91dda7cd6c74cd3f67027d8607e53069e891` |

Local verification for this artifact is limited to structure, resolvable local
links/anchors, source identities, whitespace and manual V2. V1 is reserved for the
conductor; its structural result cannot establish business policy or runtime
acceptance. No generation, runtime setup, plan update or commit is needed or
authorized for this document.
