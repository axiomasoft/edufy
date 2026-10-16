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

The existing `VettingOwnerTest::world()` doubles Identity facts, Files replacement
and prescreen (`tests/Feature/Vetting/VettingOwnerTest.php:390`); the runtime
fixture checks an actual owner LOGIN and rejects a surrounding transaction
(`packages/testing/src/OwnerRuntimeFixture.php:16`). These tests do not supply
the missing admission. F08c1's visibility callback remains implemented, but its
prior green evidence does not establish F08c2 or distributed prepare/K2.
