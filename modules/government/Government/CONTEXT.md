# Government — паспорт модуля

**Registry:** `Government` · `gov` · `Government\` · `modules/government/Government/src/`

**Registry dependencies:** `Journal`, `Platform`, `Identity`, `Files`, `SchoolOrg`, `Contingent`, `Analytics`

## Назначение

Country/region/ministry hierarchy, ministry staff authority, school jurisdiction history
and privacy-filtered government read models.

## Термины

- Jurisdiction is time-bounded ministry authority over a school.
- Ministry view is a filtered aggregate, not direct access to school/person tables.

## Данные

Owns registry-listed `org_*` government tables, ministry staff tables and `gov_*` projections.

## Публичные порты

`modules/government/Government/src/Contracts/`; `MinistryJurisdiction`,
`MinistryVisibilityTarget`, `MinistrySeeLevel` and `MinistryVettingProcess`.

## Зависимости

Uses declared Platform, Identity, Files, SchoolOrg, Contingent and Analytics Contracts.
Files owns private documentary attachments; Contingent supplies the prescreen port.

## Инварианты

- Jurisdiction history is temporal and non-overlapping.
- Ministry views expose no direct PII and apply suppression/visibility levels.
- Government writes only its registry-owned tables.
- FSM-23 approvals atomically create bounded, verified ministry membership, audit and outbox.
- Renewal preserves closed history; expiry is enforced on every authorization request and by the nightly job.

## Точки входа

`modules/government/Government/src/GovernmentServiceProvider.php`, jurisdiction readers,
ministry access policies and snapshot/projection jobs.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Government`.


## Static-review repairs (2026-10-16)

K2 approval replay checks current reviewer authority before receipt lookup.
Government derives the command hash from the object, operation, actor and
approval body; a supplied `request_hash` grants no identity. Receipt lookup is
bound to the specific operation. Generic wire replay remains separate (F04/F05).

Daily projections retain School's source metadata in `source_provenance` and
expose it through the ministry reader. Legacy rows without it remain missing;
a finished local generation never upgrades partial source history to complete.
The new provenance column refuses destructive downgrade once used. Government
worker fencing/pointers, real vetting boundaries and resumable Files export
remain open F08/F09/F11; this repair does not certify those protocols.

Vetting basis has an owner-local `basis_revision` (legacy/default zero). Each
resubmission advances it atomically with the documentary basis and resets the
prescreen. SQL rejects unversioned basis edits. Moderation receives that revision
with the existing snapshot/hash format; the adapter and local FSM reject results
for a different revision. A used revision refuses destructive schema downgrade.
Human-resolution delivery and Files actor/object prepare/K2 remain separate F08 work.

Files prepare authority for `ministry_staff_verification` is an authenticated
Files-only `government.visibility.check` callback. Its Government scope ID is
the verification's ministry ID; purpose is exactly `attachments.prepare`.
Only the current non-candidate platform reviewer of an in-review documentary
basis with stored completed prescreen is allowed; the response carries
`basis_revision`. This grants no download, replace, approval or membership.
Actor-bound input/prepare before locks and complete K2 integration remain F08 work.

## Documentary approval: reviewer admission prerequisite (F08c2)

Source audit on 2026-10-16 at `eb4bf1261c996d86df484d61674655fdbb26ec5a`:
there is no existing Government vetting command/user admission that supplies an
opaque `audience=files` credential for the same canonical reviewer. Documentary
approval prepare before SQL locks is blocked on that contract. This audit does
not implement the actor context, prepare, or K2 recovery.

### Existing boundaries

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

### Contract needed to resume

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

## Vetting owner reads outside FSM locks (F12, partial)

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
The actor-ID-only entry supplies no same-account opaque Files credential; the Q01 /
F08c2 admission prerequisite above also blocks the documentary part of F12. Moving
that mutation outside SQL without its accepted prepare/staging and recovery inputs
would retain remote-success/local-rollback risk. Existing fixtures do not establish
real Files preparation, exact-set K2 pending/used custody or distributed acceptance.
F12 Government remains open until those original criteria are proved.

## Contingent export intent and Files callback (F11)

The existing trusted `ContingentExportPublisher::publish` admission receives the
official account and its ephemeral Files credential. An optional request key
resumes one intent; without it, identical account/school/ministry/content selects
the same intent. Government retains snapshot IDs, format, request/content hashes,
size, the returned file ID, phase operation IDs, outcome and a fenced lease. It retains
neither bytes nor credentials. Reconstruction uses only the captured snapshot
set and rejects a changed body; new snapshots cannot silently enter a retry.

Phases are `upload → bytes → scan → attach → ready`. Each external call starts
with a persisted unknown outcome. A kill or lost response reuses the same phase
and operation ID after lease expiry. Files persists the (caller service, create
operation UUID) receipt in its upload intent, including across owner process
restarts. Upload UUIDs remain independently allocated. Government binds the returned
UUID once at the live, fenced upload-to-bytes transition; it cannot replace or reset
that binding. Pre-repair raw-UUID receipts remain recoverable for their original
caller, without adopting another caller's upload.
Raw bytes use that upload resource as their idempotency key. Status is a current
query under a stable ID, so pending never becomes a cached clean answer. Expired
unwritten uploads fail closed; they do not silently create a replacement. A byte
intake 404 means missing/expired and not applied, so Government durably retains
`phase=bytes,outcome=rejected` and clears the lease. Re-publishing that intent
performs no further Files IO. The existing protocol cannot resume this terminal
intent; a deliberately admitted new export request is separate work and retains
the old custody. Transport loss remains unknown and retries the same resource.
A same-byte retry of a committed pending File reschedules its scan before returning;
this closes commit-before-enqueue without a second upload or a fabricated clean
verdict.

For `contingent_export`, Files constructs the existing visibility scope purpose
as `attach_file.attach.file_<32 lowercase UUID hex>.sha256_<64 lowercase hex>`
or `downloads.authorize.file_<UUID hex>.sha256_<hash>`. Frozen envelope/payload
schemas are unchanged. Government accepts these only from Files in the exact
school scope. Binding requires the captured file/hash, attach phase, canonical
requesting account and current ministry authority. Download additionally requires
ready; Files independently requires a current clean verdict. Existing legacy
releases retain download authorization; legacy pending rows lack recoverable
operation IDs and are not promoted to ready.

Files checks upload caller/school/purpose, current Identity account and current
Government object permission. Serving a receipt validates that same account's
credential again. Changed grants or jurisdiction deny an existing receipt.
External IO runs outside SQL transactions; phase commits fence request, phase,
lease token and expiry. Both owners refuse downgrade while pending or used export
custody exists. No service credential grants user authority.

`ContingentExportRuntimeTest` runs real Government/Files/Identity apps and runtime
LOGINs. Its snapshot/configuration, current-authority revocation fact and clean
scanner are explicit fixtures. SIGKILL and lost-response transport fixtures cover
every external phase; concurrent publish, stale takeover, body conflict and
pending/used downgrade refusal are covered separately. Dedicated recovery fixtures
exercise distinct authenticated upload callers in new kernels/processes, a clock
advanced past the original 15-minute deadline, and SIGKILL between File commit and
actual Files queue insertion/consumption with the default pending scanner. These fixtures do not
certify production source/scanner availability. The production scanner binding
is still `PendingByDefaultScanner` (pending/skipped); original F11 production
completion remains blocked until an actual scanner/provider is configured and
proven with the same Files-owned immutable content.

The existing `VettingOwnerTest::world()` doubles Identity facts, Files replacement
and prescreen (`tests/Feature/Vetting/VettingOwnerTest.php:390`); the runtime
fixture checks an actual owner LOGIN and rejects a surrounding transaction
(`packages/testing/src/OwnerRuntimeFixture.php:16`). These tests do not supply
the missing admission. F08c1's visibility callback remains implemented, but its
prior green evidence does not establish F08c2 or distributed prepare/K2.
