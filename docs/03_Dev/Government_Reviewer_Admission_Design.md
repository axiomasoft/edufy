# Government documentary reviewer admission

**Accepted design, 2026-10-17; partial runtime implementation, full acceptance OPEN.** The owner first delegated the D1/A choice («выбери самый правильныый вариант»), then accepted this concrete contract with native suitability checking: «Принимаю, но убедись, что это лучшее решение». Accepted document SHA-256: `a112ee311e1ae6273579ef99ad6ce4224d7f6db19d0140ed90b54f4ea3cbfd57`, Git `5010520a`. The native suitability requirement does not claim a universal optimum or atomic remote revocation.

The accepted design uses an Identity-owned session-authenticated interactive relay for one documentary approval. Identity issues separate `government` and `files` credentials for the same canonical account. Government prepares the exact committed Files version before SQL locks, then rechecks fresh reviewer, expiry, binding and basis revision under its FSM lock. Secrets are never durable. Backend delegation and cookie forwarding are not authorized.

**Current implementation and limits.** [Identity relay](../../modules/identity/Identity/src/Presentation/Http/ReviewerRelayController.php), [Government admission](../../modules/government/Government/src/Application/Vetting/ReviewerAdmission.php), [prepare/status](../../modules/government/Government/src/Application/Vetting/ReviewerPreparation.php) and locked approval are implemented within their saved component proofs. Documentary applicant submit/resubmit staging, complete K2/recovery, actual human Moderation producer/authority and full owner acceptance remain OPEN. Fileless and completion doubles do not prove those paths. Current contracts are the [Government](../../contracts/government/http/v1/operations.json) and [Files](../../contracts/files/http/v1/operations.json) catalogs; this document does not install a route or confer a permission.

Scanner removal at accepted ancestor `66f88707` remains: no scanner field, route, job, verdict or clean-scan predicate is reintroduced. Immutable bytes/version/hash, K2, expiry, hold and recovery remain. School usage/cost metering, homework teacher/recovery decisions, source coverage and public facts are separate [accepted decisions and open obligations](Product_Followup_Brief.md).

The specification below preserves the original source criteria and test matrix. Original checkout observations and preparation evidence are historical; proposed terminology there describes the design-stage delta rather than a new owner approval requirement. Actual implementation is bounded by its runtime proof, never inferred from design acceptance.

## 1. Original obligation and coverage boundary

The required original excerpt is
historical `F08c2--approved-identity-entry-design-source.md` (quoted verbatim here),
paragraphs beginning “Выполни только” and “При совместимой реализации”:

> Выполни только **F08c2: trusted reviewer actor context и Files prepare до SQL locks для documentary approval**. Сначала установи, какой существующий trusted command/user entry вправе предоставить opaque credential audience=files того же canonical reviewer. Government submit/fire сейчас получают только actorId; Identity exchange требует текущую Identity-owned session. Если подходящего admission/delegation протокола нет, сохрани конкретный разбор и следующий контрактный шаг; не изобретай новый endpoint, service principal или forwarding cookies ради теста.
>
> При совместимой реализации подготовь одну ограниченную часть: явный эфемерный actor context, same-account validation, стабильный operation ID, exact file version set из owner snapshot, expected_revision=basis_revision и Files scope ministry/ministry_id. Credential не сохранять в моделях, audit/outbox, receipts, command body/hash или логах. Owner IO — до SQL locks; перед применением под FSM lock заново проверять reviewer и basis revision. Полный K2 commit/recovery и перестройку submit/resubmit staging оставь отдельными частями, если они не входят в выбранное малое изменение. Нельзя просто обернуть сетевой handler в atomic registry transaction.

This child's applicable obligation is a faithful, complete, source-backed concrete
design and DoR for that next step following adopted A. Its V2 can prove preparation
only. The exact original runtime predicates map to the following specification;
every runtime row remains **parent OPEN**, never a child runtime PASS:

| Original criterion | Exact design coverage | Future actual-owner evidence |
|---|---|---|
| Trusted entry, actorId is not credential; Identity-owned session | §§2–3, Identity session relay | T01–T03 |
| Explicit ephemeral actor context; same canonical reviewer | §§3–4, separate validation of G/F | T01, T04–T07 |
| Stable operation ID before first IO | §5, S/P and immutable binding | T08–T10 |
| Exact immutable version set from owner snapshot | §§4–5; singleton basis version, never latest lookup | T08, T11 |
| expected_revision=basis_revision; ministry/ministry_id | §§4–6, exact prepare request/callback | T08, T11–T12 |
| No credentials in durable surfaces or command body/hash/logs | §§3–4, 8; transient auth envelope only | T03, T07, T16 |
| Owner IO before SQL locks, no atomic wrapper around network handler | §6, wire prepare hook before local registry | T13–T14 |
| Reviewer/revision/binding recheck under FSM lock | §§6–7, refreshed observations then local predicate | T06, T11–T15 |
| Full K2/recovery and submit/resubmit may be separate | §§7, 9, explicit children | T09–T10, T15; staging acceptance in its child |
| Preserve the Files visibility callback and other verified work, module boundaries, frozen contracts | §§2, 4, 7–10 | T12, T15–T16 plus affected regressions |

The source's historical gate/commit/push/plan-update directions belong to the
coordinator and are superseded for this child by the current design-only scope and
CHECKS cadence. No runtime suite, DB, gate, vendor sync, cache mutation, lifecycle
command, model/reviewer launch, commit or push is part of this delivery.

## 2. Existing capabilities and compatibility facts

| Source | Verified capability / limit | Design consequence |
|---|---|---|
| Identity `routes.php:10–19`, `IdentityLoginController:24–71`, `IdentityLoginCsrf:14–29` | `/identity/csrf`, login/logout/session; cookie `identity_session`; unsafe methods check CSRF even in tests | Keep the relay in that exact Identity web/CSRF group; no Government cookie login |
| `IdentitySessionGate:48–90`, `ExchangeActorCredential:16–44` | Current Identity session/account required; random 32-byte opaque secret, stored SHA-256, audience, session/principal revisions, 60s credential TTL | Call the existing issuance use case locally inside Identity after current-session admission; never exchange by actorId |
| `IdentityWireController:23–27`, `IdentityServiceProvider:83–121`, `CredentialStore:23–25` | Internal exchange also requires an authenticated foreign service caller; a self-caller is forbidden | A browser cannot safely use internal exchange with an embedded bearer. No Identity→Identity HTTP, self-service key or cookie forwarding |
| `ValidateActorCredential:19–47`, validate response schema | Online validation checks audience, credential/session expiry/revocation, revisions and blocked/deleted/merged account; response has no session ID or object rights | Validate G and F independently; equal account IDs prove same canonical account. Equal numeric session revisions do not prove same session |
| `ExchangeActorCredential:18`, `PrincipalHandlers:43–55` | Audience is a bounded nonempty string, not a global audience allowlist; service allowlists list operation IDs only | Relay fixes audiences to `government` and `files`; no user-supplied audience and no claim that existing global audience ACLs exist |
| Government routes/catalog/service manifest and `MinistryVettingProcessHandler:50–91` | No vetting command admission; submit/fire accept actorId/payload only; local `government.vetting.execute` is not user authentication | Add the narrow admission described here; keep submit/resubmit/other edges out of its API |
| `MinistryVettingPolicy:49–55`, `VettingOwnerReads:31–53,124–139` | Platform, current non-candidate platform administrator; per-invocation observations, no owner IO inside SQL | Canonical account comes only from validation; refresh facts after prepare in a new observation phase |
| Government `CONTEXT.md:70–76,138–148`; Files `HttpObjectPermission:47–67` | Existing Files-only callback permits exactly documentary `in_review` + stored completed prescreen, purpose `attachments.prepare`; returns basis_revision | Preserve callback and all deny cases; it grants no download/replace/approval permission |
| Files `FilesHandlers:54–94,123–153`, `PrepareAttachments:61–120` | Current principal/object auth before registry; exact ordered version list/revision retained, prepare TTL 15min | Use existing prepare schema; status/replay must reauthorize, receipt TTL does not extend credential TTL |
| `CallContext:34–48`, `WireKernel:67–90,154–172` | One ephemeral actor credential in envelope; no second-credential carrier; hash excludes credential | G uses existing auth envelope. Operation-specific sensitive header is a proposed addition, not an existing CallContext feature |
| `tools/bin/db:809–949`, Government `K2Binding:40–75` | Existing K2 callable by government_runtime; checks caller/actor/object/scope/revision, immutable versions/hash, expiry, rebind and consumed request hash | Reuse narrow K2; no new SQL grant, foreign ORM or claim that the old replacement path is repaired |

Owning paths in this table are repository-relative under their respective module
`src/` unless specified. The evidence source manifest stores full paths and hashes.
The generated Government capability slice has `government.vetting.execute` and
`government.vetting.guard_expiry` available=true. Reuse both checks; that metadata
does not deliver an HTTP admission, deployed allowlist or external Moderation source.

## 3. Chosen interactive producer: Identity session relay

Proposed route: `POST /identity/government/vetting/approve`, in Identity's existing
`web` + `IdentityLoginCsrf` group. This is a narrow action adapter in the existing
Identity login/audience boundary, not a new app, service principal, generic proxy,
Government login UI or product entrypoint D. It accepts a reviewer action from an
Identity-origin form/client; it does not add case discovery or document download.

Request JSON, exact allowed fields (additional fields rejected):

```json
{
  "operation_id": "<UUID S>",
  "verification_id": "<UUID V>",
  "ministry_id": "<UUID M>",
  "expected_revision": 4,
  "basis_verified": true,
  "review_notes": null
}
```

`basis_verified` must be literal true; `expected_revision` is an integer ≥0;
`review_notes` is null or ≤2000 Unicode characters. That limit is a proposed
admission limit, not an assertion about the existing unbounded local array port.
UUIDs must be valid. No actor/account/audience/file list/prepared ID, arbitrary
edge, offline override, headers, URL or credential can be supplied through this
body. The ministry is only an expected binding; Government derives the actual
ministry from its record and rejects a mismatch without disclosure.

1. Require JSON and valid CSRF; resolve `identity_account_id` and current session
   through `IdentitySessionGate::current`. An expired/revoked/blocked/deleted/merged
   login yields 401. Bad CSRF yields 419; schema invalid yields 422. A supplied
   actorId cannot select a different account. Apply the existing login ingress
   protections and a bounded relay request rate (proposed 10/minute/session; 429).
2. Before the first Government HTTP request, explicitly save a bounded nonsecret
   session reference `{S, account_id, V, M, expected_revision, command_hash,
   created_at}` in the existing Identity-owned session store. Maximum four active
   references per session; a fifth fails 409 until an old terminal reference is
   removed. Same S with changed account/body fails 409. No credentials, review
   notes or entire request are saved there. Release any session-store SQL
   transaction/lock before network IO. The client retains S across retry/re-auth;
   losing a session never authorizes minting a different S for an unknown outcome.
3. Re-read the current session, issue G=`government` and F=`files` using the same
   current `LoginSession` through the local existing issuance use case. If either
   issuance fails, do not send a command. The relay fixes both audiences in code.
   There is no service bearer→actor or actorId→credential conversion. Issuance
   leaves only the existing Identity credential hashes in Identity's own table.
4. Send one Government request with the deployment's Identity→Government pair
   bearer, G in the existing ephemeral `actor_credential` envelope, F in the
   proposed sensitive header below. Do not send Cookie, CSRF, password or incoming
   Authorization headers. Use fixed configured HTTPS owner URL, certificate
   verification, no redirects and existing wire budgets; never client-selected URL.
5. Return minimal Government outcome and S, with `Cache-Control: no-store` on all
   relay replies. No credentials are returned to the browser. Destroy the
   invocation context in `finally`; no background/queue capture or session write
   of the context. PHP reference disposal is not a promise of cryptographic memory
   zeroization. The relay does not decide reviewer/object authority.

Re-authentication uses existing Identity login, not a relay refresh token. Issue
fresh G/F only on another authenticated interactive request. Status uses the same
session/CSRF admission via proposed
`POST /identity/government/vetting/approval-status`, body `{operation_id:S,
verification_id:V,ministry_id:M}` only. It issues G/F anew as needed, performs a
query, never silently approves or prepares. State/revision changes require the
reviewer to inspect the current basis and explicitly submit a new decision.

## 4. Government admission and accepted design wire changes

Proposed operation `government.vetting.approve`,
`POST /internal/v1/vetting/approve`, command, sensitive timeout, success HTTP200
with the frozen success value `status=done`, `revision=basis_revision`,
`data.result={verification_id:V,status:"approved"}`. Intermediate network/lock
failure uses the existing error envelope and correct outcome; it is not an
HTTP200 approval or a queued accepted command. This synchronous admission does not
promise to finish after the user leaves.

Use the existing command envelope, S as `operation_id`, a correlation UUID,
nullable causation ID, `scope={type:"government",owner:"government",id:M,
purpose:"vetting.approve"}`, required nonnull `expected_revision`, reason null.
Payload has exactly `{verification_id:V,basis_verified:true,review_notes:null|string}`
with the same limits as §3. The JSON command payload/body that can be retained or
hashed contains **no credentials**. As already required by frozen wire, the
transient HTTP authentication envelope contains G; it must be stripped before any
durable command capture. This distinction does not permit storing raw HTTP bodies.

Proposed operation-specific transport addition:
`X-Edufy-Files-Actor-Credential: <opaque F>` on these Government vetting endpoints
only, HTTPS, 1–4096 bytes, exactly one nonblank value; duplicate/comma-combined,
control-character, oversized or missing values fail closed. The relay uses the
native issued 43-character base64url credential, not a made-up token. No second
JSON property is added to the frozen shared envelope. No generic header forwarding
is added to WireClient. An Identity-local adapter validates the declared catalog
request/response and uses the existing HTTP transport budgets and outcome mapping
with this one fixed header. Its endpoint is deployment-configured. Government's
dedicated controller constructs a nonserializable invocation-scoped
`ReviewerActorContext` with sensitive G/F fields before entering WireKernel; the
scoped handler registration captures this exact context. Other routes cannot read
it. Reset it on every exit and long-lived worker request; never use a persistent
container singleton or arbitrary `request()->header()` inside the FSM.

The kernel's command authorization hook, **before registry replay and before any
transaction**, must require service caller `identity`, the exact route/scope/
purpose, and this context. It calls `identity.principals.validate` twice using the
Government→Identity bearer, fixed audiences `government` for G and `files` for F,
G/F in each validation call's existing ephemeral auth envelope. Require complete
valid responses, equal canonical `account_id` and equal `principal_revision`,
positive remaining expiry and current revisions; derive reviewer R from these
responses only. Session revision integers need not match across sessions. Validate returned
expiry syntax; never trust an expiry sent in the command. No validate caching.
The relay issues from one session; Government cannot independently prove equal
session IDs from the current response schema and does not need to for same-account
A. Do not add a session-ID disclosure merely to compare revision integers.

Load V only in platform TenantContext. Require ministry=M, documentary basis,
`in_review`, stored prescreen completed, expected revision=current basis revision,
and `MinistryVettingPolicy::reviewer(R, snapshot)`: current platform administrator,
R≠candidate. Invalid service auth is 401/403; actor/object denial is 403 without
revealing foreign objects; authorized stale revision is 409 `stale_revision`.
Wrong audience, account mismatch and missing ephemeral context are 403 before any
prepare or result access. Result replay always revalidates G/F and current reviewer
rights; it never treats a known actor ID or a receipt as admission.

Government→Files prepare uses the **unchanged** `files.attachments.prepare`:

```json
{
  "operation_id": "<persisted UUID P>",
  "correlation_id": "<current correlation UUID>",
  "causation_id": "<S>",
  "actor_credential": "<F: transient authentication envelope only>",
  "scope": {"type":"ministry","owner":"files","id":"<M>","purpose":"attachments.prepare"},
  "expected_revision": 4,
  "reason": null,
  "payload": {
    "file_version_ids": ["<committed basis_file_id>"],
    "target_type": "ministry_staff_verification",
    "target_id": "<V>"
  }
}
```

Files independently validates F online for `files` and authenticates the Government
caller; it does not trust Government's claimed R. Its existing callback is
Files→Government `government.visibility.check`, canonical account R, V/type as
above, scope `{type:"government",owner:"government",id:M,purpose:"attachments.prepare"}`.
The reply must be visible with revision=expected basis revision. No G, F, cookie or
authorization grant is forwarded in that callback. Preserve all Files visibility callback negative cases.

## 5. Persisted operation binding and exact version snapshot

S identifies the reviewer's approval decision. Government durably admits a
nonsecret immutable intent, uniquely `(caller_service="identity", S)`, in a short
owner-local SQL transaction **before** Files IO. Proposed owning table:
`gov_vetting_approval_intents`, with additive migration/registry/catalog work in its
implementation child; it does not exist because this document names it.

The record holds S, canonical R, V, M, basis revision, exact ordered version UUIDs,
the captured basis/request/case/subject binding, approval fields/hash, randomly
generated P, timestamps, observed prepare expiry and outcome/checkpoint. It stores
no credential, credential hash, session cookie or raw request. Only Identity's
existing credential table stores credential hashes. Government's derived input
hash covers operation, canonical actor, scope/object, expected revision and all
approval data; neither client `request_hash` nor credentials/tracing are authority.
Preserve the existing K2 hash fields/semantics when passing the local approval
payload; bind the larger captured snapshot in the intent and final comparisons.

For the current single-document model the set is exactly `[basis_file_id]` from
the **committed** Government verification snapshot, with basis_revision. Files IDs
are immutable version UUIDs (`File` rows), not a logical “latest file” pointer.
Never resolve a newer version by name, accept client file IDs or query Files tables
through Government ORM. A null/missing legacy basis is not a documentary approval;
it stays denied or goes through its separate offline/staging path. Files proves
accepted immutable hash/version; the approval child does not fabricate a hash or
introduce a version-resolution endpoint. More than one basis file needs a future
explicit owner snapshot contract; this child does not broaden the singleton model.

Under the admission lock, same S and same actor/input reuses P; same S with changed
actor is forbidden and changed body/scope/revision is idempotency_conflict. Two
concurrent requests cannot allocate two P values. Commit this intent before making
the first prepare call; never regenerate S/P for a timeout. P is also the existing
prepare response's `prepared_operation_id` (not the Files row UUID). P binds only
one actor/object/scope/exact set/revision. A new basis requires a new explicit S/P
after reconciliation; no overwrite of the old intent. Keep intent/result custody
at least 7 days and at least twice the configured maximum consumer retry horizon;
unknown/pending custody is never pruned merely because the horizon expired.

## 6. IO ordering and final current-facts checks

1. Reject ambient SQL transactions at admission. Authenticate/validate G/F; load
   committed owner snapshot, current reviewer facts and appointment settings;
   admit/reuse S/P in the short transaction above. No network runs in it.
2. Wire command preparation hook runs outside the registry transaction. For a new
   compatible intent call Files prepare with P and the exact snapshot. For a
   retained terminal Government outcome, skip prepare but still perform current
   result authorization. A terminal approved result cannot use the Files visibility callback
   (which correctly denies approved objects); authorize it through current
   Government reviewer policy and retained actor/object/input binding instead.
3. After prepare/status completes, discard the earlier owner observations and
   validate **both** credentials again online, same R and principal revision;
   refresh current administrator, candidate existence and appointment policy facts.
   Re-read V without locks and compare the full captured binding. Do not reuse
   `VettingOwnerReads`' initial cached administrator boolean after a slow prepare.
   A changed principal revision fails this invocation; re-auth/retry is explicit.
4. Build a fresh invocation-only observation with validated account/revisions,
   expiries, reviewer result, exact subject/basis/request/case and policy binding.
   Proposed local observation budget: ≤2 seconds from the start of this final
   refresh through final effect checks, and strictly before either credential
   expiry. Use monotonic elapsed time and UTC expiry, fail closed on date rollover
   or clock inconsistency. This is a bounded local freshness check, not a reusable
   authority lease. It grants no background execution right.
5. Only now acquire the local registry/intent lock and Government FSM row lock in
   a fixed order. Use a proposed 200ms local lock wait bound, recheck remaining
   time **after each blocking lock**, and before commit. If freshness expires,
   rollback/release, then a new interactive attempt must redo online reads outside
   locks. Never call Identity, Files, Moderation or Platform from a retry closure
   under SQL. Existing `K2Binding::retry` attempts must also obey this deadline;
   they cannot carry stale facts across arbitrary retries.
6. Under the lock rerun reviewer policy using that final observation and current
   Government subject: platform, R≠current candidate, administrator observed true;
   require basis_revision, basis kind/reference/file, user/ministry/submitter,
   requested_until/position, request_id/case_id/prescreen completion to match.
   Check current FSM state, intent S/P/R/hash/set/revision, prepared expiry and
   policy snapshot/version/override/freshness. Rerun guard/expiry logic with the
   refreshed observation and current policy binding. Reject an absent observation.
7. Apply only local FSM/K2/receipt/audit/outbox effects in that transaction. Remove
   approval's legacy `replaceBasis()` call; never fall back to its FQCN,
   `replace_attachments.replace` or `government/null` context. Other staging paths
   remain separate children. No new object permission is implied by removing IO.

The current implementation is a useful base for these checks, not proof of them.
In particular, its observation is memoized for an invocation; it must be refreshed
after Files IO by the approval implementation, not described as already fresh.

**Revocation semantics:** online observations see every expiry/revocation/account
or administrator change committed before the relevant owner read. Final refresh
catches changes during prepare. Local lock delay cannot outlive the observation
budget or credential expiry. A revocation committed in Identity **after the last
owner response** is not synchronously observable inside Government's SQL lock.
Neither the current validate response nor K1 asserts a linearizable administrator
grant. This design follows the existing pre-lock current-facts observation model;
it does not promise atomic cross-owner revocation. If the parent requires that
stronger predicate, implementation is blocked on a separately adopted fenced
authority protocol; raising TTL, adding hidden SQL grants or performing HTTP under
lock is not a solution. Test the precise observation boundary (T06/T14), and retain
this residual race explicitly in parent acceptance/review.

## 7. TTL, outages, unknown outcomes and K2 custody

Credential TTL is 60s from issuance. Existing exchange records now+60s, even if the
session expires sooner; online validation additionally enforces actual session
expiry/revocation. Effective authority therefore ends at the earliest session or
credential invalidation, not at the advertised credential expiry alone. G and F
can have different issued/expiry instants. The 15min prepared receipt TTL confers
no continuing actor permission. No automatic renewal, worker exchange, stored F,
refresh-token scheme or extension of that TTL is introduced.

| Event | Required outcome / recovery |
|---|---|
| Missing/wrong/revoked/expired G or F; different canonical accounts | 403, no new prepare/effect/result disclosure; retained unknown intent remains intact; login again if appropriate |
| Identity outage before new effect or replay access | Fail closed, 503/not_applied for that local attempt; no cached principal fallback; prior remote outcome may remain unknown |
| Government/Files/config allowlist missing | 401/403/501 or unavailable as appropriate; actual deployment prerequisite, never fake GREEN |
| Files denial/stale snapshot or current hold/incomplete state | No approval; authorized stale is 409, object/actor denial is 403; preserve receipt/custody and current hold rules |
| Files connect refusal, known not_applied | Keep S/P/input; bounded explicit interactive retry with fresh G/F and current rights |
| Files timeout/lost reply | Keep prepare_unknown for S/P, no approval and no new ID; status/reconcile first, then reuse exact P only if safe |
| Government lost reply / crash | Interactive status S after current admission; local terminal intent+receipt+effect are atomic; no new approval merely because client saw a timeout |
| Prepared receipt expires before final commit | Reject; never consume expired pending prepare or extend it in place. Reconcile old S/P; a new explicit reviewed decision may allocate S'/P' only after no prior approval is proven |
| Local lock/deadlock/serialization retry | Existing bounded retry classes only; same S/P and exact input; refresh outside locks if observation no longer valid |
| Rights removed after prepare | Final owner refresh denies new effect; prepare may remain pending until existing expiry/custody handling. No approval permission transferred to worker |
| Crash after final commit | Authorized terminal status/replay returns same approval, no second membership/audit/outbox/K2 binding |

No current Files status operation is assumed. To honor frozen “unknown first
status/reconcile”, propose the following narrow additions, delivered before an
unknown-recovery runtime claim:

* `government.vetting.approval_status`, query,
  `POST /internal/v1/vetting/approval-status`: existing query envelope with G and
  sensitive F header, same Government scope, purpose `vetting.approval_status`,
  payload `{approval_operation_id:S,verification_id:V}` only. Authenticate caller
  identity and same-account/current reviewer/result binding before any lookup.
  HTTP200 `status=done`, `revision=current basis_revision`,
  `data.result={approval_operation_id:S,state:absent|prepared|prepare_unknown|approved|conflict|expired}`.
  A foreign actor/object gets 403; an absent record is visible only for an
  authorized V. A changed basis is conflict, not permission to overwrite it.
  Status never invokes prepare or applies a domain effect.
* `files.attachments.status`, query,
  `POST /internal/v1/attachments/status`: caller government, F in existing envelope,
  same Files ministry scope and purpose `attachments.prepare`, payload exactly
  `{prepared_operation_id:P,target_type:"ministry_staff_verification",target_id:V}`.
  Reuse Files current canonical actor/object callback authorization before local
  status locks. HTTP200 `status=done`, revision null,
  `data.result={prepared_operation_id:P,state:absent|in_progress|prepared|consumed|expired,
  prepare_input_hash:null|string,expires_at:null|UTC_datetime}`. Hash is the
  existing nonsecret prepare command input hash. Only bound authorized results
  return a hash/expiry; absent/in_progress return nulls. Hash mismatch with the
  admitted exact prepare is conflict, never acceptance. No arbitrary file metadata
  or unbound receipt lookup is exposed.

Files status must serialize with the **same caller/P command execution fence**
after remote authorization. The existing Postgres registry uses transaction advisory
key `hashtextextended(sha256("files\\0government\\0" + P), 6051)`; status must use
that exact namespace/key (NUL separators, P's persisted lowercase UUID spelling)
with a nonblocking transaction lock, not a new unrelated mutex. If busy it reports
in_progress; absence without that fence cannot prove absence at the SQL observation
because a prepare may still be committing. Under the fence it reads existing
command/prepared custody without pruning or rewriting
terminal outcomes. Government maps in_progress to prepare_unknown; prepared must
match the exact admitted input and expiry, then the reviewer may retry the same S
to perform final current-facts refresh and commit. Absent permits exact-P retry
only after the authoritative fence observation; expired preserves old custody.
An absent Files or Government status is an observation, not cancellation of an
older invocation still doing pre-lock IO/admission. It authorizes only exact S/P
retry, never fresh IDs or a declaration that the older invocation cannot commit.
Government status uses its local S execution/intent fence for the same reason.
Unexpected consumed without the local atomic Government result is conflict for
operator reconciliation, not a reason to fabricate approval. Government returns
its own terminal approved status without querying a callback that denies approved
objects. These are proposed compatible catalog/schema/handler additions; generic
wire replay alone is not being relabeled as an already existing status protocol.

Existing K2 remains `files.commit_binding_v1(P, basis_revision)` on the Government
connection, `government_runtime`, with existing transaction-local actor/object/
ministry scope/request-hash context. No HTTP there. Membership, Government terminal
intent/receipt/audit/outbox and Files consumed/binding/audit effects commit together
or roll back. Compare the exact intent/file set before entry; K2 independently
checks its receipt versions and accepted hashes. Preserve purpose checks in the
producer, prepare receipt binding and existing function safeguards. Hold/retention
policies and used-custody downgrade guards are preserved, not waived. This child
does not deliver or prove the full K2 lifecycle, recovery worker or staging.

## 8. Security boundary and required registration

Assets are documentary bytes/hash/version custody, reviewer identity, ministry
membership, pending intent and the two short-lived secrets. The relay owns session
authentication; Government owns reviewer/object authorization and approval; Files
owns bytes/prepare/binding; Identity remains canonical principal authority.

| Threat | Enforced design boundary / negative acceptance |
|---|---|
| Spoof actorId, swap F, use service bearer as human authority | Fixed session issuance; independent G/F online validation, same-account and current object policy; T02/T04/T05 |
| Confused deputy / arbitrary audiences or destinations | Exact action/audiences/URL, identity-only caller allowlist, fixed header; no generic proxy; T03/T07/T12 |
| Replay after role loss, basis change or expiry | Reauthorize before result, bind R/S/P/snapshot; final refresh/deadline; T06/T08/T11 |
| Secret disclosure in transport diagnostics/durable captures | Strip G/F/Authorization/Cookie/CSRF/password before persistence, request/response logging, traces and error reporting; T16 |
| Duplicate/concurrent approval, timeout ambiguity | Durable S/P before prepare, local atomic effects, fenced status and bounded retry; T09/T10/T15 |
| Stale observation / slow remote calls / lock contention | IO outside transactions, independent lock probes, final refresh and strict deadline; T13/T14 |

Redaction applies to the whole ephemeral envelope and custom header, not just
`__debugInfo` or `SensitiveParameter`. Disable raw body/header capture at ingress,
HTTP middleware, APM, reverse proxy and fixture request-recorders on these routes;
emit allowlisted operation/correlation IDs, owner, safe code/outcome only. No secret
or secret-derived hash in models, session draft, audit/outbox, receipt, job,
exception message, command hash or evidence. Do not enqueue the context or serialize
WireClient/OperationRequest. Session cookie is HttpOnly, Secure, host-only, same-site
at the existing Identity origin; verify deployment settings rather than claiming
that setting the cookie name in IdentityServiceProvider proves these flags.

| Producer → consumer | Existing state | Required implementation/registration |
|---|---|---|
| Interactive client → Identity relay | Login/CSRF/session exist, relay absent | Two Identity-local routes/controller, fixed action validator/adapter, bounded nonsecret session refs, no browser service key |
| Identity → Government | Vetting admission absent | Government approve/status operation catalogs and request/response schemas, routes and scoped handlers; Identity consumes and Government provides both; configured pair bearer/hash allowlist limited to those operations |
| Government → Identity | Current account/admin/directory reads declared; validate not consumed | Add `identity.principals.validate` to Government consumes and deployment Government→Identity operation allowlist; reuse current reader operations; no exchange permission for Government |
| Government → Files | Prepare provided by Files, not consumed by Government | Add prepare/status to Government consumes, status to Files provides/catalog/schemas; pair allowlist for only these required operations, preserve unrelated existing grants |
| Files → Identity | Validate already consumed | Verify actual deployed pair URL/bearer/hash/validate allowlist; do not assume manifests install secrets |
| Files → Government | Visibility already provided/consumed | Verify actual Files→Government visibility allowlist and Files visibility handler; no credential forwarding or wider purpose |
| Government runtime → K2 | Existing narrow government_runtime EXECUTE | Reuse as-is; no Identity→K2, role membership or foreign-table access grant |

Pair bearers are ≥32-byte random deployment secrets; receiver stores hashes with
bounded current/previous rotation. The document contains no secret values. Native
production HTTPS/peer verification and testing-only HTTP exceptions remain frozen.
Missing registration or deployment material is a prerequisite for runtime proof,
not a blocker to finishing this design and not evidence of a delivered protocol.

Routine choices under adopted A: locating the session relay in Identity, issuing
two fixed audiences through existing local issuance, header/class/route names,
exact typed context, S/P binding, singleton immutable snapshot, limits and fresh
pre-lock checks. No repeated A/B, serviceprincipal, naming or school-budget approval
question is needed. The concrete **new wire surface and information permission**
must still be reconciled/adopted as one contract delta: Identity→Government
approve/status admission, the second sensitive credential carrier, and authorized
Files prepared-status disclosure/fencing. These are explicit proposed additions,
not pre-existing grants or automatic adoption by analysis. Atomic cross-owner
revocation or durable delegated execution would be genuinely different trust
protocols beyond A; neither is proposed as a hidden implementation convenience.

## 9. Bounded implementation children and DoR

These are existing implementation boundaries, not a new queue or permission to start successors. Original criteria remain. The first three have component implementations; the remaining rows and full runtime acceptance are OPEN.

| Proposed child | Owned change / prerequisite | Exit evidence and remaining scope |
|---|---|---|
| `interactive-admission` | Reconcile/adopt §3–4 contract delta; Identity relay and Government scoped admission; manifests/catalogs/allowlists, no domain effect exposed until prepare integration | Actual login→G/F→Government and negatives T01–T07/T16; do not enable a command that can bypass prepare |
| `prepare-intent-status` | Admission dependency; Government durable S/P/snapshot intent, exact Files prepare adapter, proposed Files/Government status contracts and fencing | T08–T14 actual owners; no K2 success claim; pending prepare cannot grant membership |
| `locked-documentary-approval` | Prior two; fresh observation/context enters FSM/K2, removes only approval's legacy replacement, final intent/result atomicity | T01 positive end-to-end, T06/T11/T13–T16; scoped approval readiness only, not all staging/recovery |
| `documentary-k2-recovery` | Approval implementation and existing K2 custody | Crash/unknown/used/pending/expiry/hold recovery T09–T10/T15 across actual runtime LOGINs; no saved user credentials or new worker authority |
| `submit-resubmit-staging` | Separate applicant authority/attachment staging design in existing bounds | Committed row/exact version/revision visible to other connections before callback; resubmit invalidates old prescreen; no unknown-object callback bypass |
| `moderation-current-resolution` | Existing human hold/revision work retained; actual current observation/resolution producer | Current case/request/basis and meaningful deny/hold/outage/resolution delivery; stored completion alone is not full current Moderation acceptance |

Remaining documentary owner-wide acceptance and Government export/rebuild/recovery
work are not performed or closed by these design rows. No missing Moderation or
other external provider becomes an accepting double. Full parent completion needs
all original runtime acceptance and its actual prerequisites, not all rows marked
“designed”.

Design DoR, checked against the evidence manifest:

| ID | Applicable child requirement | Completion evidence |
|---|---|---|
| D01 | Exact original wording/criteria retained, no parent promotion | §1 and source SHA-256 |
| D02 | Prior receipt/CONTEXT, reviewer D1/A and accepted owner decisions read | §§1–2; source hashes and owner-decisions extract |
| D03 | Actual Identity session/CSRF/issuance/allowlist constraints used | §§2–3, source line references |
| D04 | Concrete producer/consumer/request/response/ephemeral transport and denial semantics | §§3–4, 7–8 |
| D05 | Same-account current actor/object rights, no fabricated authority | §§4, 6, 8 |
| D06 | TTL/session/revoke/outage/re-auth and no durable secrets | §§3, 6–8 |
| D07 | Stable IDs/exact snapshot/revision/scope/purpose and replay conflicts | §§4–7 |
| D08 | Pre-lock IO, post-IO refresh and final locked checks, atomicity limits explicit | §§6–7 |
| D09 | Compatible additions/prerequisites distinguished from adopted frozen contracts | §§2, 4, 7–9 |
| D10 | Bounded children, positive/negative actual-owner fixtures and checks | §§9–10 |
| D11 | Scanner-removal preservation and independent owner decisions/no excluded work | Introduction, §§7–10 |
| D12 | Focused source hashes, evidence index, unchanged source proof and V1 | §11 and ignored evidence |

DoR here means ready for coordinator contract reconciliation and bounded
implementation assignment. It does not mean proposed public contracts are already
adopted, deployment credentials exist or runtime predicates have passed.

## 10. Actual-owner acceptance and fixture choices

Future tests use the canonical host runner and independent Identity, Government
and Files apps/runtime LOGINs. `tools/testing/OwnerApplications.php` supplies the
existing boot/serve isolation pattern; committed owning fixtures use each owner's
runner-selected runtime and guard marker. Do not copy its env/passwords into logs.
Identity owns canonical accounts, password/admin/session/credential setup; Government
owns ministry/candidate/verification/settings; Files owns accepted immutable bytes,
versions and receipt/binding observations. No Government import of Identity/Files
models or cross-schema fixture inserts by Government runtime.

The existing `canonical-accounts.php` only creates accounts. The existing
`government-export-actor.php` opens a session and issues F directly; it is useful
as an owning fixture example but **does not prove interactive login admission**.
`PrincipalProtocolTest` uses the older `Tests\TestCase`/RefreshDatabase harness and
a testing caller; it is source evidence, not evidence of a migrated actual-owner
three-app test. Existing `VettingOwnerTest` includes explicit Files/Identity doubles.
Retain those component tests; add a dedicated proposed
`ReviewerAdmissionOwnerTest` in Government, with separately owned Identity/Files
fixture scripts and named owner-boundaries discovery. Do not repair A01/A02 or
load vendor/root tests to make this pass.

| ID | Scenario / meaningful assertions (future, NOT RUN) |
|---|---|
| T01 | Actual HTTP CSRF→password login→relay→Government validates G/F→Files validates F→Government callback→prepare→locked K2 approval. One canonical non-candidate reviewer, exact ministry/version/revision; exactly one membership, approval receipt/audit/outbox/binding. Verify all runtime LOGINs with nonsecret identities |
| T02 | No/bad CSRF, missing/expired/revoked session, blocked/deleted/merged account, forged actor_id/account_id body. No command/prepare/membership; no bearer exposed to browser |
| T03 | Browser cannot internal-exchange with only cookie or actorId; service bearer without current Identity session cannot issue reviewer credentials; no supplied URL/audience/edge/credential/header injection accepted; no Cookie forwarding |
| T04 | Independently valid G(R1) and F(R2), wrong/swapped audiences, forged or empty credentials. Deny before prepare; use real Identity issuance/validate rather than permissive principal double |
| T05 | Valid same-account pair for candidate, non-admin, former admin, unknown/foreign ministry/verification, non-platform context. No effect and no retained result disclosure |
| T06 | Revoke credentials/session/admin or advance principal revision while prepare is paused. Final refresh denies; receipt may remain pending, membership/audit/outbox unchanged. Repeat authorized result access after role loss also denies |
| T07 | Duplicate/oversized custom header, missing context, non-identity authenticated caller, credentials in body rejected; second request on same long-lived process cannot inherit first context |
| T08 | Inspect actual prepare request after redaction: persisted P, exact committed singleton file-version UUID, V/type, expected basis_revision, ministry/M, purpose. Change client IDs/request_hash cannot select versions or actor |
| T09 | Lose Files reply after prepare commit, crash before local checkpoint, then actual fenced status and explicit same-S/P retry. Exactly one prepare; old receipt retained. No blind new-ID retry |
| T10 | Concurrent same S/body produces one P and one result; changed actor/body/revision/scope/object/set conflicts. Concurrent Files status while prepare holds execution fence reports in_progress, never false absent |
| T11 | Commit resubmit/basis_revision/file/request/case/prescreen/subject change from independent connection during prepare or before lock; reject stale without membership. Missing/changed immutable version/hash, expiry or rebound K2 rejects; no latest-file substitution |
| T12 | Preserve the Files visibility callback: only Files caller, correct type/object/ministry/scope/purpose, current reviewer, documentary in_review/completed. Deny download/replace/other caller/offline/incomplete/hold/withdrawn/outage; existing contingent-export branch unchanged |
| T13 | Pause each real outbound Identity/Files/Platform call. Government transactionLevel=0, independent verification/intent row lock succeeds; ambient caller transaction rejects before network. Registry prepare hook must also be outside SQL |
| T14 | Revoke after initial validation but before final refresh: denied. Hold SQL lock past freshness/credential expiry: rollback without HTTP under lock. Explicitly record post-final-owner-response revocation race; do not assert nonexistent linearizable remote fencing |
| T15 | Fault at membership/audit/outbox/intent finalization/K2, before/after commit and lost reply. Atomic rollback or authorized identical retained outcome, no duplicate binding/membership/notification; pending/used custody and immutable bytes/version/hash preserved; hold/expiry/lifecycle regressions retained |
| T16 | In-memory sentinel secrets for G/F/bearer/cookie/password/CSRF: assert absent from DB/session drafts/audit/outbox/receipt/job/logs/traces/errors/evidence, including transport failures and replay; refreshed G/F leave command hashes unchanged. Record only boolean redaction assertions, never sentinel values |

Proposed implementation commands below are **NOT RUN in this design child**.
Run serially after implementation/fixture discovery is ready. Future fixture files
must be committed to their owning test app before cross-process use. Preserve the
canonical filtering rule: `ClassTest($|::test_name)` when selecting a method.

```bash
export EDUFY_TOOLS_UID="$(id -u)" EDUFY_TOOLS_GID="$(id -g)"
php tools/bin/test government ReviewerAdmissionOwnerTest
php tools/bin/test government VettingOwnerTest
php tools/bin/test identity ReviewerRelayOwnerTest
php tools/bin/test files GovernmentPrepareStatusOwnerTest
docker exec --user "$EDUFY_TOOLS_UID:$EDUFY_TOOLS_GID" -w /app edufy-pint_tools php tools/bin/isolation government --level=0 --out=storage/hybrid/f08c2-implementation/isolation
docker exec --user "$EDUFY_TOOLS_UID:$EDUFY_TOOLS_GID" -w /app edufy-pint_tools php tools/bin/isolation identity --level=0 --out=storage/hybrid/f08c2-implementation/isolation
docker exec --user "$EDUFY_TOOLS_UID:$EDUFY_TOOLS_GID" -w /app edufy-pint_tools php tools/bin/isolation files --level=0 --out=storage/hybrid/f08c2-implementation/isolation
```

The three new class names are fixture/test destinations to implement, not current
discovered tests or a promise of passing counts. Reuse only the existing
`edufy-pint` project / `edufy-pint_tools` container after checking its mount matches
the candidate; no new Compose project/build/prune/cleanup. Each isolation command
includes level 0 **and CDA**; exit 0 only means the probe ran, so inspect the JSON
findings and adopted ratchet. Changed PHP needs Pint in the same container on exact
changed paths. Manifests/contracts/ledger and any new owning schema/catalog/rollback
checks follow actual changed inputs, before group checks. Coordinator selects the
ordinary group gate once at the group checkpoint; this design does not repeat a
broad green gate or propose root artisan/vendor tests. Runtime logs need exact
commands, exits, run IDs, source/fixture digests and redacted evidence paths.

## 11. Design evidence and verdict interpretation

Ignored evidence is in
`storage/hybrid/f08c2-approved-identity-entry-design/` — `../../storage/hybrid/f08c2-approved-identity-entry-design/` (unavailable historical provenance; not current proof or a required read).
`index.json` links focused source SHA-256 values, the canonical owner-decisions
extract, document hash, command results and the D01–D12 self-check with original
coverage mapping. No whole-repository/vendor snapshot or credential material is
needed. Required read-only plan sources and prior receipt were read as specifically
requested; no plan source/state was written and no lifecycle action was run.

V1 is the exact `git diff --check`. V2 is the supplied manual procedure applied to
this explicit design child: verify D01–D12 against source-backed contract detail,
coverage and evidence, including unchanged source hashes and the documentation-only
change boundary. It is **preparation/design proof only**. All T01–T16 and original
full documentary/export runtime acceptance remains OPEN. Historical design checks did not run that acceptance; later bounded component proofs do not close it. The old runtime FAIL remains history; owner acceptance of the design is recorded separately. Missing actual runtime
providers/registrations/fixtures must block the corresponding implementation child
with evidence and a concrete resumption condition; doubles cannot close them.
