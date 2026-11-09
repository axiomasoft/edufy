# Government — паспорт модуля

**Registry:** `Government` · `gov` · `Government\` · `modules/government/Government/src/`

**Registry dependencies:** `Journal`, `Platform`, `Identity`, `Files`, `SchoolOrg`, `Contingent`, `Analytics`

## Purpose

Country/region/ministry hierarchy, ministry staff authority, school jurisdiction history
and privacy-filtered government read models.

## Ubiquitous language

- Jurisdiction is time-bounded ministry authority over a school.
- Ministry view is a filtered aggregate, not direct access to school/person tables.

## Owner

`government` — government

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Jurisdiction history is temporal and non-overlapping.
- Ministry views expose no direct PII and apply suppression/visibility levels.
- Government writes only its registry-owned tables.
- FSM-23 approvals atomically create bounded, verified ministry membership, audit and outbox.
- Renewal preserves closed history; expiry is enforced on every authorization request and by the nightly job.

### Contingent export intent and Files callback

The existing trusted `ContingentExportPublisher::publish` admission receives the
official account and its ephemeral Files credential. An optional request key
resumes one intent; without it, identical account/school/ministry/content selects
the same intent. Government retains snapshot IDs, format, request/content hashes,
size, the returned file ID, phase operation IDs, outcome and a fenced lease. It retains
neither bytes nor credentials. Reconstruction uses only the captured snapshot
set and rejects a changed body; new snapshots cannot silently enter a retry.

Phases are `upload → bytes → attach → ready`. Each external call starts
with a persisted unknown outcome. A kill or lost response reuses the same phase
and operation ID after lease expiry. Files persists the (caller service, create
operation UUID) receipt in its upload intent, including across owner process
restarts. Upload UUIDs remain independently allocated. Government binds the returned
UUID once at the live, fenced upload-to-bytes transition; it cannot replace or reset
that binding. Pre-repair raw-UUID receipts remain recoverable for their original
caller, without adopting another caller's upload.
Raw bytes use that upload resource as their idempotency key. Expired
unwritten uploads fail closed; they do not silently create a replacement. A byte
intake 404 means missing/expired and not applied, so Government durably retains
`phase=bytes,outcome=rejected` and clears the lease. Re-publishing that intent
performs no further Files IO. The existing protocol cannot resume this terminal
intent; a deliberately admitted new export request is separate work and retains
the old custody. Transport loss remains unknown and retries the same resource.
A same-byte retry of a committed File returns the same accepted immutable version,
including after a process dies before its HTTP byte acceptance reply.

For `contingent_export`, Files constructs the existing visibility scope purpose
as `attach_file.attach.file_<32 lowercase UUID hex>.sha256_<64 lowercase hex>`
or `downloads.authorize.file_<UUID hex>.sha256_<hash>`. The existing envelope/payload
authority schemas remain unchanged. Government accepts these only from Files in the exact
school scope. Binding requires the captured file/hash, attach phase, canonical
requesting account and current ministry authority. Download additionally requires
ready; Files independently requires accepted bytes and unchanged version/hash custody. Existing legacy
releases retain download authorization; legacy pending rows lack recoverable
operation IDs and are not promoted to ready.

Files checks upload caller/school/purpose, current Identity account and current
Government object permission. Serving a receipt validates that same account's
credential again. Changed grants or jurisdiction deny an existing receipt.
External IO runs outside SQL transactions; phase commits fence request, phase,
lease token and expiry. Both owners refuse downgrade while pending or used export
custody exists. No service credential grants user authority.

`ContingentExportRuntimeTest` runs real Government/Files/Identity apps and runtime
LOGINs. Its snapshot/configuration and current-authority revocation fact are
explicit fixtures. SIGKILL and lost-response transport fixtures cover
every external phase; concurrent publish, stale takeover, body conflict and
pending/used downgrade refusal are covered separately. Dedicated recovery fixtures
exercise distinct authenticated upload callers in new kernels/processes, a clock
advanced past the original 15-minute deadline, and SIGKILL between File commit and
the HTTP byte acceptance reply. These fixtures do not certify production source
availability or supply the missing trusted admission.

The existing `VettingOwnerTest::world()` doubles Identity facts, Files replacement
and prescreen (`tests/Feature/Vetting/VettingOwnerTest.php:390`); the runtime
fixture checks an actual owner LOGIN and rejects a surrounding transaction
(`packages/testing/src/OwnerRuntimeFixture.php:16`). These tests do not supply
the missing admission. The documentary visibility callback remains implemented, but its
prior green evidence does not establish reviewer admission or distributed prepare/K2.

### Documentary prepare intent and status

The adopted interactive Identity relay supplies distinct ephemeral Government and Files
credentials for the same canonical reviewer. `ReviewerAdmission` validates both online,
current administrator/candidate facts and the committed in-review documentary snapshot.
No actor-ID-only fallback or saved credential is admitted.

`gov_vetting_approval_intents` retains immutable caller/S/reviewer/input, subject/basis/
request/case/prescreen snapshot, the singleton immutable version UUID and one random P.
Admission commits before Files IO. Compatible retries reuse P; changed actor is forbidden,
changed input conflicts, and changed current snapshot cannot overwrite the intent.
`ReviewerPrepareClient` uses the adopted ministry/M, attachments.prepare, expected basis
revision and target ministry_staff_verification/V; its nonsecret input hash matches the
existing Files command hash. Correlation IDs and refreshed credentials do not change it.

Approval preparation runs before the wire registry transaction. After Files IO it refreshes
both principals, administrator/candidate and the full owner snapshot. Local registry,
intent and verification locks use a 200ms wait bound and a monotonic two-second observation
budget, constrained by both credential expiries and UTC date/clock consistency. No HTTP
runs under these locks. The owning atomic registry rejects durable 5xx outcomes; the
approval handler still returns 501 with rollback, without entering FSM/K2, granting
membership or writing an approval result. Appointment policy/effect integration belongs
to locked-documentary-approval.

The accepted government.vetting.approval_status now performs current same-account and
reviewer authorization, then observes Files through files.attachments.status before the
local S execution/intent fence. Authorized V with no intent can return absent. A retained
intent with remote absent or in_progress remains prepare_unknown; it never authorizes
fresh IDs, cancellation, an unattended retry or approval. Exact prepare hash/expiry and
current snapshot are required for prepared; expired/conflicting custody is preserved.
Status performs no prepare or domain transition. Unknown/pending intent/result custody
is never automatically pruned; thirty days is a minimum. Immutable SQL guards and
rollback checks retain pending and used custody, with owning registry/generated catalog.

ReviewerPreparationOwnerTest uses actual HTTP/login and Identity/Government/Files runtime
LOGINs, accepted bytes/version/hash, actual callback/prepare/status, concurrent S/P, a
Files execution fence, lost reply, SIGKILL before Government checkpoint, expiry/hash
conflicts, resubmission and late-response/lock delays. The resubmission scenario names its
legacy replacement no-op and stored-prescreen FSM fixture; neither delivers applicant
staging or current Moderation. The adopted observation cannot see revocation committed
after the final owner response; the next admission/status rechecks it online.

At that predecessor boundary, approval deliberately remained unavailable. The following
section supersedes its 501/effect limits; the wider parent remains OPEN.

### Locked documentary approval

After durable S/P preparation/status, Government refreshes both credentials, current
reviewer/candidate and appointment policy outside SQL. Invocation-local facts expire
within two monotonic seconds and before credential/prepare expiry, with UTC date/clock
checks. The existing registry/intent/FSM locks have a 200ms wait bound; local checkpoints
run after blocking SQL and before commit. Current subject/basis/request/case/prescreen,
reviewer, policy snapshot/override and exact immutable version binding must still match.
The named FSM, public K2 function, membership, Files consumption/binding, local receipt,
audit/outbox, intent and command outcome commit on the same Government connection.
Unknown results and injected post-write failures roll back these effects together;
the independently committed preparation remains in custody for explicit status/retry.

Approval no longer calls legacy replaceBasis. Submit/resubmit retain their separate
staging seam. The Identity relay delivers only schema-validated success/status bound
to the operation, object and applicable revision; malformed/secret-bearing owner replies
fail closed. Approved replay/status reauthorize current same-account reviewer rights and
retained binding locally, without the in_review-only Files callback. Refreshed credentials
do not change command hashes or duplicate effects. No credentials enter durable intents,
outcomes, audit/outbox, session references, jobs or diagnostic output.

Actual-owner tests cover password login/CSRF through Files/K2, concurrent/replayed S,
revocation during prepare, stale named resubmit, immutable/expired/rebound versions,
pre-lock IO probes, SQL lock contention, freshness/credential expiry, local policy change,
post-write rollback and a lost successful HTTP reply. Accepted bytes and stored prescreen
remain fixtures; the named resubmit no-op exists only in the owning test fixture.
Revocation after the final owner response retains the adopted observation race.

Parent OPEN: broader approved-result/custody recovery, applicant staging, current
Moderation producer/resolution, remaining documentary vetting/export/owner-IO and independent
acceptance. Deployment still requires real scoped pair credentials/allowlists, HTTPS,
current policy and ingress/APM redaction. Q05's no-antivirus baseline is preserved.

## Owned data

Owns registry-listed `org_*` government tables, ministry staff tables and `gov_*` projections.
`gov_school_fact_inputs` and `gov_school_fact_backfills` retain Government's
accepted school facts and backfill request custody; producer source tables
retain their existing owners.

Таблицы (owns_tables карточки модуля): `gov_school_fact_backfills`, `gov_school_fact_inputs`, `idt_ministry_staff`, `idt_ministry_staff_verifications`, `org_countries`, `org_ministries`, `org_regions`, `org_school_ministry_history`.

<!-- generated:contracts -->
## Public commands

- `government.vetting.approve`

## Public queries

- `government.jurisdictions.read`
- `government.tenants.read`
- `government.territories.read`
- `government.vetting.approval_status`
- `government.visibility.check`

## Published events

- `gov.school.jurisdiction_changed`
- `gov.vetting_notification.requested`

## Consumed contracts

- `files.attach_file.attach` (`files`): `Government\Application\Ports\Files\StoreGeneratedFile::attach`
- `files.downloads.authorize` (`files`): `Government\Application\Ports\Files\ResolveDownload::resolve`
- `files.replace_attachments.replace` (`files`): `Government\Application\Ports\Files\ReplaceAttachments::replace`
- `files.uploads.create` (`files`): `Government\Application\Ports\Files\StoreGeneratedFile::create`
- `identity.global_grants.holders` (`identity`): `Government\Application\Ports\Identity\PlatformAdministratorDirectory::administratorIds`
- `identity.principal.resolve` (`identity`): `Government\Application\Ports\Identity\AccountReader::exists`
- `identity.principal.resolve` (`identity`): `Government\Application\Ports\Identity\AccountReader::isPlatformAdministrator`
- `moderation.prescreen.request` (`moderation`): `Government\Application\Ports\School\PrescreenPort::start`
- `moderation.prescreen.status` (`moderation`): `Government\Application\Ports\Moderation\CurrentPrescreen::current`
- `platform.lifecycle_school_directory.read` (`platform`): `Government\Application\Ports\Platform\LifecycleSchoolDirectory::schoolIds`
- `platform.settings.snapshot_v2` (`platform`): `Government\Application\Ports\Platform\SettingsPort::resolveMany`
<!-- /generated:contracts -->

**Зависимости.** Uses declared Platform, Identity, Files, SchoolOrg, Contingent and Analytics Contracts.
Files owns private documentary attachments; Contingent supplies the prescreen port.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

### Static-review repairs (2026-10-16)

K2 approval replay checks current reviewer authority before receipt lookup.
Government derives the command hash from the object, operation, actor and
approval body; a supplied `request_hash` grants no identity. Receipt lookup is
bound to the specific operation. Generic wire replay remains separate.

Daily projections retain School's source metadata in `source_provenance` and
expose it through the ministry reader. Legacy rows without it remain missing;
a finished local generation never upgrades partial source history to complete.
The new provenance column refuses destructive downgrade once used. Government
worker fencing/pointers, real vetting boundaries and resumable Files export
remain open in the vetting, projection and export protocols; this repair does not certify those protocols.

Vetting basis has an owner-local `basis_revision` (legacy/default zero). Each
resubmission advances it atomically with the documentary basis and resets the
prescreen. SQL rejects unversioned basis edits. Moderation receives that revision
with the existing snapshot/hash format; the adapter and local FSM reject results
for a different revision. A used revision refuses destructive schema downgrade.
Human-resolution delivery and Files actor/object prepare/K2 remain separate documentary-vetting work.

Files prepare authority for `ministry_staff_verification` is an authenticated
Files-only `government.visibility.check` callback. Its Government scope ID is
the verification's ministry ID; purpose is exactly `attachments.prepare`.
Only the current non-candidate platform reviewer of an in-review documentary
basis with stored completed prescreen is allowed; the response carries
`basis_revision`. This grants no download, replace, approval or membership.
Actor-bound input/prepare before locks and complete K2 integration remain documentary-vetting work.

## Entry points

**Публичные порты.** `modules/government/Government/src/Contracts/`; `MinistryJurisdiction`,
`MinistryVisibilityTarget`, `MinistrySeeLevel` and `MinistryVettingProcess`.

**Точки входа.** `modules/government/Government/src/GovernmentServiceProvider.php`, jurisdiction readers,
ministry access policies and snapshot/projection jobs.

## Tests

Run `tools/bin/suite government Government <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Government --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

### Historical reviewer admission audit (F08c2)

The audit below records the pre-admission baseline. The implemented preparation, status
and locked approval boundaries are described at the end of this passport.

Source audit on 2026-10-16 at `eb4bf1261c996d86df484d61674655fdbb26ec5a`:
there is no existing Government vetting command/user admission that supplies an
opaque `audience=files` credential for the same canonical reviewer. Documentary
approval prepare before SQL locks is blocked on that contract. This audit does
not implement the actor context, prepare, or K2 recovery.

#### Existing boundaries

- `src/Contracts/MinistryVettingProcess.php:10` and `:22`: `submit` and `fire`
  accept an actor ID and payload, with no credential/context argument.
  `src/Application/Vetting/MinistryVettingProcessHandler.php:50` and `:60`
  implement those signatures. Existing reviewer checks establish current platform
  administrator facts for that ID; they do not establish possession of a user's
  credential (`src/Domain/Fsm/Policies/MinistryVettingPolicy.php:47`).
- `routes.php:9` and `src/GovernmentServiceProvider.php:260` register only
  territories/read, jurisdictions/read and visibility/check. The Government
  operation catalog (`contracts/government/http/v1/operations.json`) and service
  provides (`apps/government/service.json:25`) contain no vetting command.
  `government.vetting.execute` is an available local capability, not a user
  admission or a credential delegation protocol. The ministry authorization
  panel (`src/Authorization/MinistryPanelProvider.php:20`) supplies roles/scopes,
  not a vetting transport or an Identity session.
- Identity's exchange requires its current owner-local session and account:
  `modules/identity/Identity/src/Presentation/Internal/IdentityWireController.php:23`,
  `IdentityServiceProvider.php:88`, and
  `src/Presentation/Internal/PrincipalHandlers.php:25` in that module.
  `src/Application/Principals/ExchangeActorCredential.php:16` additionally checks
  session audience, expiry/revocation and current account state. Its request
  schema accepts only `payload.audience`; an actor ID, service bearer or existing
  audience credential cannot replace this session. `PrincipalClient::exchange`
  sends that existing request; it adds no delegation. Identity cookies/CSRF
  belong to Identity's routes (`modules/identity/Identity/routes.php:10`).
- Files requires the opaque credential and resolves its account online with
  `audience=files` before prepare:
  `modules/files/Files/src/Infrastructure/Clients/HttpCanonicalActor.php:17` and
  `src/Presentation/Internal/FilesHandlers.php:44` / `:106` in that module.
  Government's `filesContext()` supplies no credential, uses random operation
  IDs and scope `government/null` (`src/GovernmentServiceProvider.php:223`).
  Government does not yet declare consumption of `files.attachments.prepare` or
  `identity.principals.validate` (`apps/government/service.json:39`).
- The existing replacement path is still incompatible with prepare:
  `HttpFilesReplaceAttachments::replace` uses `files.replace_attachments.replace`
  and purpose `replace_attachments.replace`; `replaceBasis()` sends a PHP FQCN.
  Approval calls it from `transitionAction()` after `fireLocked()` has taken
  the verification row lock (`MinistryVettingProcessHandler.php:105`, `:234`,
  `:350`). Submit creates the row and replaces its basis inside the creation
  action (`:187`); a callback on another connection cannot see an uncommitted
  row. Forwarding a credential alone would not repair these paths.

#### Contract needed to resume

The owner must identify an existing trusted admission with the missing delivery
semantics, or approve an admission/delegation contract defining how the current
reviewer and that same account's opaque Files credential reach Government.
No endpoint, service principal, cookie forwarding or new exchange behavior is
selected by this audit. A caller-supplied actor ID or credential in the durable
command payload is not a substitute.

After that contract is available, the bounded approval implementation must use
an explicit ephemeral actor context, validate same-account identity, and obtain
the exact file version set and `basis_revision` from the committed owner snapshot.
It must call `files.attachments.prepare` with a stable operation ID,
`expected_revision=basis_revision`, target `ministry_staff_verification`, and
Files scope `ministry/ministry_id`, purpose `attachments.prepare`, before SQL
locks. Under the final FSM lock it must recheck the current reviewer, revision
and exact binding. Credentials must stay out of models, audit/outbox, receipts,
command body/hash and logs. Owning consumer registration and deployment caller
permissions must cover the agreed operations before real distributed acceptance.
Full K2 commit/recovery and submit/resubmit staging remain separate work.

### Vetting owner reads outside FSM locks (partial)

`MinistryVettingProcessHandler` prepares Identity account/reviewer facts, administrator
recipients and appointment settings before its FSM transaction. `VettingOwnerReads`
retains these observations only for that invocation and clears them on success or
failure. Guards and policies consume the `Contracts\VettingOwnerFacts` interface;
its container alias resolves the same scoped `VettingOwnerReads` instance used by
the command handler. The final guard/policy checks use the observed account IDs plus current
Government-owned ministry/membership facts. User commands retain their actor and
payload in local closures; the locked verification must still match its candidate,
ministry, submitter, basis/revision, request, case and prescreen completion. Repeated
approval refreshes reviewer authority before returning an existing result.
The actual settings adapter uses a local policy snapshot and can pull Platform on
a miss. Preparation binds its snapshot version/value/freshness and appointment
override; final SQL checks reject a changed or expired binding before approval.

Submit, user transitions, prescreen entry and moderation resolutions reject ambient
caller transactions before owner IO. Direct guard/policy reads under SQL also refuse
an absent observation. Expiry, membership grants, audit and notification outbox
publication remain local SQL operations; K1/K2 retain their existing SQL semantics.

Prescreen captures its request and basis in the same short transaction. Moderation
and administrator discovery run after that transaction. A pending `prescreen` state
can resume after a process/local-finalization failure; the HTTP adapter reuses its
persisted request UUID as the existing wire operation ID. Finalization rechecks the
captured binding, and a completed request cannot emit the same transition again.
Unavailable/incomplete moderation retains the existing fail-closed behavior and
cannot authorize approval. The owner tests use named collaborator fixtures and a
Moderation HTTP contract double, with actual `government_runtime` LOGIN, independent
connection locks, stale-basis/request checks and atomic audit/outbox rollback.

**Still open:** Files replacement in submit/resubmit/approval remains in FSM actions.
The actual HTTP replacement adapter refuses any active transaction before building
its call context or invoking transport; outside SQL its existing wire behavior is
preserved. This precondition prevents forbidden IO and rolls back an attempted
FSM replacement; it supplies no Files prepare, staging or approval authority.
The actor-ID-only entry supplies no same-account opaque Files credential; the
documentary reviewer admission prerequisite above also blocks locked Files replacement. Moving
that mutation outside SQL without its accepted prepare/staging and recovery inputs
would retain remote-success/local-rollback risk. Existing fixtures do not establish
real Files preparation, exact-set K2 pending/used custody or distributed acceptance.
Government owner-IO separation remains open until those original criteria are proved.
