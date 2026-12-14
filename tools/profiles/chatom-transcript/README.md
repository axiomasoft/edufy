# DEPRECATED — Isolated Chatom transcript candidate

Community now loads `agentools/chatom` directly from the pinned private
checkout. Enable the Messenger Chatom driver and set
`MESSENGER_CHATOM_BRIDGE_ENABLED=true` to register the bridge. The host must
provide durable intake and delivery authority before processing turns.
The SHA overlays and installation steps below are historical only.

Package 9 composition: the optional host implementation is now the Composer
library `modules/community/Messenger/integrations/transcript`, installed as
`edufy/messenger-transcript` by this profile. Ordinary Messenger has no AgenTools
production imports. Installation and explicit provider activation are separate:
installing the library grants no text, assistant membership or cleanup authority.
The ordinary Chatom core pin is selected independently for its existing host APIs;
the profile's AgenTools packages, version alias and Laravel/Opis pins stay opt-in.
Historical statements below about the transcript implementation belonging to
ordinary `src/` describe earlier compositions.

The late committed revisioned owner-reference APIs require the separate optional
tuple Chatom `272b40183fadd3a672eb67573b9e3b813b3c35a7` and AgenTools
`c22815ad5d123a9986610c12b1512de3dff589d4`. Use clean frozen checkouts at these
revisions. Chatom core is byte-identical to ordinary `a55111c6`; the additional
interfaces belong to its optional integration. AgenTools changes only its Chatom
adapter relative to the prior tuple. Earlier pin/result statements remain history.

Owning policy continuation, 2026-11-02: the approved Content policy exposes only
explicit `student_safe` string sections of accepted, currently applicable published
KB entries. `content.visibility.check` authenticates the community credential and
checks current learner/class/school/age/geo facts; parents require current
guardianship and teachers a current class assignment. Teacher-only and unclassified
sections deny for every viewer. Publication basis, withdrawal and material revision
remain owning Content decisions. `CONTENT_CHAT_TRANSCRIPT_ENABLED` defaults to
false; its Identity/School/Platform/Moderation endpoints and service credentials
must be explicitly configured. The legacy visibility request shape remains
readable and does not acquire a Files or human transcript grant.

The trusted `TranscriptTextSettings::ownerReferences` binding uses the existing
AgenTools publisher. `TranscriptOwnerReferenceProducer` selects actual published
section/artifact refs for an exact private native channel and verifies current
owners before export. Its immutable selection pin joins the profile version.
The destination checks grants for that channel's sole human outside the SQL
transaction, then attests only the exact immutable response/reference operation.
Pinned Content refs are rechecked against the current owner revision at display.
No owner passage or artifact body enters the stored transcript through this binding.
Artifact generation and business Action definitions remain separate contracts.

New technical P10 copies use exactly 86400 seconds, pinned by
`+technical-retention.v1`. Retrying existing registrations preserves their original
expiry. Native holds, unresolved work, purge reservations, staged-write handling
and content-free tombstones retain their existing protections.

Post-revoke cleanup has a separate opt-in binding. Platform's operator API
`TranscriptCleanupGrants::issue` and console command
`transcript-cleanup:grant <school> <manifest> <new-credential-file>` issue a maximum
five-minute exact execution credential only when
`PLATFORM_TRANSCRIPT_CLEANUP_ENABLED=true`. The new file is private and stdout
contains only grant metadata. The job binds tenant/session/source/watermark,
dependency, operation/hash, configured store and a nonempty complete inventory of
at most 1000 registered payloads and their copy hashes. Supported dependencies are
source closure, context and temporary payloads. No HTTP operation issues grants.
`platform.transcript_cleanup.authorize` requires both the separately configured
community service bearer and the current exact execution token; actor credentials
cannot replace it. Revocation and expiry deny even completed-operation retries
until a fresh owner grant is supplied.

Trusted deployment code supplies `TranscriptCleanupJobs` with a resolver that
obtains those credentials outside the queue envelope and constructs
`TranscriptCleanupAuthority` with the current owning grant reader. Enable
`messenger.chatom.cleanup.enabled` and register `TranscriptCleanupServiceProvider`
before Chatom definitions resolve. It consumes the existing native relay and
`SourceInvalidator`; it installs no scheduler or second lifecycle journal. Current
native closure metadata authorizes only the exact source fence. Physical cleanup
uses native bounded scan/purge/cleanup and its exact durable receipt. The copy set
is checked again after native purge reservation, before filesystem deletion.
The cleanup store cannot read/decrypt or resolve keys. Holds, unexpired copies,
unresolved work, unavailable producers and empty coverage never yield cleanup ACK.
Key/backup deletion and external stores require their own resource authority.

The new cleanup fixture uses naturally expiring legacy carrier data, real native
encrypted files/materializations and a named unknown-work row. It does not alter
the current P10 journey's 24-hour expiry or manufacture a business Action. The
marked disposable runner database owns final removal of retained audit identities.

Current execution policy (2026-11-01): this profile serves the requested integration
result. Historical per-slice reports below are checkpoints, not a queue requiring
the owner to launch another session. Follow the current Chatom integration plan
and its result-contract addendum; finish available acceptance work continuously.
If a native SwissKnifeMan plan is explicitly activated, use its own API, roles,
gates and state rather than a parallel tracker. Existing profile isolation and
write boundaries remain in force; this documentation edit adds no runtime proof.

Owning-source continuation, 2026-11-01: the owner authorized writes to the Files,
community and AiCore modules. The later “решай сам” decision authorized the missing owning P10 implementation;
that source is now in the consolidated AgenTools checkout, without a second runtime. The native
Messenger driver, held release and publisher code now live in the owning module;
they are no longer runtime overlays. `MESSENGER_CHATOM_ENABLED` defaults to false.
The existing repository branches contain the source; isolated vendors below are
qualification dependencies, not separate implementations.

Request authority consumption, 2026-11-01: optional
`Messenger\Infrastructure\Chatom\TranscriptHostAuthorization` implements the
ready PLAN2 `HostAuthorization` port. With `agentools/platform-core` installed,
construct it explicitly for a `MessengerChannelRef` using the host container's
`makeWith(..., ['channel' => $channel])`. Supply it to the owning scoped
composition; it has no automatic provider binding. It supports only
`chatom.intake`, `chatom.delivery`, and `chatom.display` for the current community
principal and an explicitly bound private school channel. Every call checks
Identity/School/AiCore/native authority; it compares native revision and reloads
the binding after owner IO. SQL transactions, wrong tenant/session/purpose,
disabled host, revoked principal/consent, outage and concurrent binding/native
changes fail closed with content-free PLAN2 error codes.

This port uses PLAN2 tenant `school-<uuid>` and session
`edufy:chatom:channel:<uuid>`; the existing owning/native `school:<uuid>` key is
preserved. PLAN2 `TenantId` rejects `:`. `SchoolTranscriptTenantMapping` now
matches exactly the current school's native and platform encodings in the real
inbox/directory/delivery adapters; it admits no tenant aliases. An assistant
instance is not an authenticated agent principal: `actingAs` and
`agentPrincipalRef` remain null. Background jobs still need their own owning
principal contract.

## P10 source registrations (2026-11-02)

The explicit text host now registers its actual input, compiled context, model
request/result and visible export with the native derived-payload repository
before ciphertext is written. Context lineage comes from retained compiler
sections; downstream payloads inherit committed parent bindings. The payload
policy rechecks all current source versions and closures on dereference, including
delivery-owner reads. A source identity index avoids rediscovering the same refs;
every use still checks fresh native visibility after current host authorization.
The index contains no grants or queued credentials.

The profile exercises exit 84 after committed bindings and before ciphertext,
fresh-process retry with the same expiry, and denial after deletion of retained
history while the immediate input remains open. The accepted text journey and
its separate intake/send/source ACK fault points remain required. Only actual
`context` and `temporary-payloads` producers are covered: no summary/memory/cache
producer, remote copy, post-revoke purge authority or cleanup ACK is fabricated.
The seven derived cleanup dependencies remain pending.

## Current artifact visibility and source closure (2026-11-02)

The explicit text provider now installs the actual current-account owner visibility
consumer and the native source-closure consumer. Neither is enabled by the ordinary
application. `ai.artifacts.visibility` checks actual published lesson summaries
for student, parent or teacher audiences and published parent recommendations.
Student summaries require the current subject account. Parent delivery requires
current guardianship and that parent's positive current `ai_parent_summary`
consent. Teacher delivery requires verified current staff and a shared teaching
or homeroom class with current student enrollment, active class and current year
(Security_Design §3). All cases require a completed matching task, current school
Commerce agent entitlement and current privacy facts. Ambiguous cross-type IDs
deny; no caller audience, source ID or staff title is a grant. The AiCore owner re-reads its objects after external IO. Principal expiry,
consent/entitlement revoke, audience changes, suppression, erasure review, owner
outage and unsupported artifact types deny disclosure. The owner returns only
reference visibility, with no artifact body or URL. Other artifact types and
assistant-principal grants remain unsupported.

`platform.erasure_review_source.requests` is now a fresh bounded owner query,
consumed by the existing AiCore privacy boundary. Explicit `AI_PLATFORM_URL` and
`AI_PLATFORM_CREDENTIAL` configure that client; missing configuration keeps the
named unavailable adapter. School and global review facts remain separately
scoped. This read is not deletion authority or an erasure completion receipt.

The owning P10 journey also deletes its actual source message. The existing native
invalidation relay delegates the source dependency to `DeliveryRepository` with
exact school tenant mapping. A committed no-reopen native tombstone and current
private-channel authority allow closure of a source that is no longer readable.
Exit 83 after the owner's durable close receipt and before Chatom ACK exercises
restart/retry of that same operation. Known successful delivery outcomes remain
successful; all seven unowned derived dependencies remain pending. This route
requires a current authenticated request and grants no post-revoke job authority.

The typed artifact test persists a synthetic published owner record through the
real privacy-guarded writer, then exercises the actual Chatom viewer projector.
This is reference-egress proof over synthetic persisted owning datasets, not a
trusted typed producer, model-generated artifact or Actions proof. Fixture teardown
removes artifact payloads and restores billing/class state; immutable task/consent
audit identities remain only until the isolated runner drops its marked database.
Model output remains checked closed text. D4–D7 and full H/A/L/V/I5.3 must be
assessed against the integration plan, not inferred from this added coverage.
The isolated runner installs community, moderation, Files, AiCore, Commerce and
Platform dependencies with Composer mirrors. It continues to use `tools/bin/test`
and invocation-owned PostgreSQL/storage; ordinary locks/vendors are not changed.

## Trusted input citation export

The explicit `TranscriptTextSettings::citeInputSource` option defaults to false.
Enabling it pins `+input-source-citation.v1` in the native profile and binds the
existing `TextResponsePublisher` to `NativeHistory::citation`. The producer reads
the actual admitted input through current Chatom viewer authority and checks its
exact tenant, channel, space, assistant and revision. It emits one v3
`agentools.ai-citation` before the DeliveryIntent hash and encrypted export are
stored. Model/client JSON and proposals cannot produce trusted nodes.

The citation stores `source_revision`. Send and viewer projection require both
current source visibility and that exact owning revision; the authorized overlay
also returns the revision. Edit, hide or deletion redacts the citation. Legacy
v1/v2 references remain readable with their original unpinned semantics; migration
does not invent a historical revision.

The real P10 journey runs the ordinary and explicit citation profiles separately.
The citation case exits 85 after the response/export/intent/checkpoint SQL commit,
then recovers in a fresh process with a fresh owner-issued credential. The saved
payload reference/hash, one model invocation and one Commerce capture remain
unchanged through recovery and strict send retry. Intake/send/source ACK crash
proofs, retained-history deletion and consent revocation remain in both cases.
The provider transport and upstream prescreen are named synthetic boundaries;
the citation producer/export and native send are actual owning code. This does
not qualify a model-generated business artifact, Content human grant or Action.

## Explicit P10 text host

The optional `agentools/platform-chatom` package in the consolidated
`/home/vostrikov/projects/packages/agentools` checkout supplies the production
`NativeHistory` implementation and `TextComposition` over the existing native
owners. `TranscriptTextServiceProvider` is registered explicitly after providing
`TranscriptTextSettings` and enabling `messenger.chatom.text.enabled`; ordinary
application activation remains off. Settings require the actual PDO/schema,
private encrypted payload store/key resolver, deployment/capability evidence,
model transport/credential reference, Commerce client, price, bounded lease,
retention and code policy. The provider installs no background credential or
managed profile publication.

`TranscriptIncomingSelection` captures the existing explicit binding locally at
native commit. `TranscriptIncomingInbox` delegates the one existing
`agentools.chatom.input` route to `PostgresInbox` and the real `IntakeRepository`;
its ACK follows the inbox/Turn/Run/wake commit. It does not add a Messenger
subscriber or a second input route. Human Messenger publishers remain intact;
assistant facts stay in native outbox/delivery instead of fabricating an account
UUID in the human owning-event contract.

The owner persists real compiled input/history and immutable code profile pins.
`AdvanceRun` uses the actual invocation journal and Commerce reservation. The
checked visible response, its typed response node and delivery intent are
committed under the native response identity before Chatom send. Completed Run
retry reads the saved encrypted export and never calls generation again.
`TranscriptResponseAuthority` performs current remote preflight outside SQL,
then rechecks native revision/binding, request/credential expiry and the owning
SQL commit fence inside Chatom Reauthorize. It is scoped to that operation and
cannot be serialized into queued authority.

Canonical installed result: **21 tests / 716 assertions / 0 skips**, with the
11 previous files still deferred. Receipt: Chatom
`var/quality/ai-transcript-implementation-20261101/profile/host-27268edf3361.json`;
command/output: `host-canonical.log`. All 586 PHP files in the five relevant
production source trees match their installed mirrors. PHPStan max, scoped Pint,
Rector and the eight overlay guards pass. Independent affected installed consumer
checks are **24 / 178**, and native model-journal checks are **22 / 229**; these
counts are not added. D2 and D3 are accepted for this text route; D4–D7 and full
H/A/L/V/I5.3 remain open.

The connected test is
`test_real_p10_text_journey_durable_consumer_ack_restart_retry_and_revoke`.
It uses real Identity/School/AiCore/community/Commerce HTTP and SQL owners,
pre-binding conversation history, the real business inbox and model runtime,
and independent processes. Faults exit after the intake commit before ACK and
after the destination commit before ACK; retries retain their source/response/
delivery identities. Every new process is a fresh authenticated request using an
owner-issued credential, with no extension of Identity's 60-second TTL.

The provider transport and prescreen upstream verdict are explicit synthetic
boundaries. The generated text is not a stored-node/pin fixture. The separate
SQL observer verifies the committed invocation intent and both actual input and
history in the compiled request before the scripted provider answers. This
qualifies owning text composition rather than a live model/provider deployment.
Knowledge/artifact/Actions display grants, background lifecycle authority,
deployment retention/keys/backups and authenticated voice/live resources remain
separate requirements. Generic Messenger registry subscribers remain empty;
the text consumer's durable ACK does not acknowledge unrelated consumers.

Typed Files viewer consumption, 2026-11-01: `MessengerTranscriptServiceProvider`
is an **explicit optional** provider after Messenger and `agentools/chatom` have
been installed and registered. It requires the enabled Chatom host; it is not
auto-discovered. It binds the existing `OwnerVisibility` seam to
`TranscriptOwnerVisibility`, which delegates Files UUIDs to the existing
`FileReferenceVisibility` port and its actual `files.references.visibility` HTTP
consumer. Default space and the current authenticated account are required on
each call. Other spaces, actor types (including an unbound assistant), owners,
malformed IDs, outage and revoke deny. Knowledge/artifact/Actions grants and the
PLAN2 trusted assistant composition remain separate open dependencies.

The typed projection checks native source grants after owner IO, then rechecks
the outer message's revision, channel and viewer grant before projecting its old
snapshot. This prevents disclosure after a concurrent hide/edit/delete/revoke.
New evidence: Chatom `var/quality/ai-transcript-consumption-20261101T151338Z`.
Actual owner Files scenarios: **3 / 90 / 0 skips**. The subsequent expanded typed
viewer scenario is **1 / 36 / 0 skips**, with an explicitly injected stored typed
node for egress testing; it does not prove AI response admission or P10. Counts
are not added. Chatom PostgreSQL component/affected scenarios: **108 / 496 / 0
skips**, with declared external owner/media doubles. PHPStan max, Pint and Rector
checks pass. Full H/A/L/V and I5.3 remain NOT ACCEPTED; the previous full profile
is historical proof for its own exact source tuple.

`community.visibility.check` now answers current message ACL/revision queries for
Files. `files.references.visibility` authenticates the forwarded community
principal and answers current ref-only display decisions without bytes, URLs or
download receipts. Native `edufy.file-ref` nodes contain only a file UUID, remain
`[File]` in shared projections, and expose the reference through a current viewer
projection. Held release preserves the immutable original text and refs and checks
the reviewer's current Files authority before its local transaction.

AiCore's opt-in `ai.chat_transcript.authority` checks current Identity, School,
consent and the private owning channel. `BindTranscript` records an explicit host
mapping in ChannelMeta, hidden from normal model serialization. Enable only in an
explicit composition with `AI_CHATOM_TRANSCRIPT_ENABLED`, `AI_CHATOM_ASSISTANT_REF`,
AI Identity/School/community endpoints and community's `COMMUNITY_AI_URL` and
`COMMUNITY_AI_CREDENTIAL`. Each caller requires its own service credential and
operation allowlist. No default assistant, runtime session or generation grant is
created. This does not implement PLAN2's HostBindings, HistorySource, execution,
Actions, cleanup, voice contracts or consumer; it supplies owning host facts.

The isolated profile now installs community, moderation, Files, AiCore and Commerce vendors.
Ordinary locks/vendors, production activation and other plans remain unchanged.
Current evidence root in Chatom:
`var/quality/ai-transcript-owning-20261101T123612Z`. Scoped real-owner checks:
**6 passed / 240 assertions / 0 skips**, 11 existing integration files deferred.
Files existing consumer: **10 passed / 128 assertions**; disabled driver unit
consumer: **3 passed / 23 assertions**. Full combined checkpoint: **146 passed / 3350 assertions / 0 skips**, 11
existing files deferred, exit 0, 516.85 s (`profile-ai/host-0c2f07eb27d6.json`).
One subsequent simplification of a mandatory binding-key access for PHPStan was
requalified by **2 / 69** actual AiCore cases (`final-ai-source-check.log`); counts
are not summed. All 17 runtime source/installed inventories, lock metadata and
8 remaining guards match. PHPStan max, Pint and contract checks pass.
Full H/A/L/V and I5.3 remain unaccepted: R12 consumer ACK, the single PLAN2-owned
P10 composition, other typed-owner grants, complete cleanup/policy/resources and
P11 voice/live resources remain the exact dependencies in the existing plan.

All checkpoints below predate this source promotion and are historical.

Latest complete candidate checkpoint, 2026-11-01: **140 tests / 3109 assertions /
0 skips**, 11 existing files deferred, exit 0, 449.43 s. Evidence in Chatom:
`var/quality/ai-transcript-result-20261101/profile/host-c52afccd69df.json`.
This includes the existing cases plus current class bootstrap/Identity checks,
age-independent OwnClassOnly/current active class checks, one connected actual-owner
MessengerPort text journey and real concurrent port send/retry under separate SQL
backends with observed lock waits. Prescreen is resolved by the real owner before
the native concurrency check; its first-time admission race is not qualified here.

The journey covers bootstrap/admission, strict key replay/conflict, history/cursor,
held release across commit-before-ACK worker death and restart, hide/revoke,
SQL rollback/recovery, owning publication and native realtime retry. Runtime edits
remain guarded overlays. A dedicated gate namespace overlay uses the existing
School readers; ordinary MessengerGate and all ordinary providers remain unchanged.

Pint, Python syntax, contracts check/export, 31 overlay guards and 15 first-party
installed inventories/metadata pass. PHPStan max has no new diagnostics: its
analysis-only generic stub describes the real OwnerAdmission instanceof guard;
one existing unused parameter is verified against ordinary source and baselined
only in the evidence config. Parallel new PLAN2 Profiles/Composition files are
installed dependency bytes, not accepted PLAN2 APIs. All five indices and unrelated
tracked inputs are preserved. Historical roots and archives remain unchanged.

**Full H/A/L/V and I5.3 remain NOT ACCEPTED.** The current unified R1–R12 matrix and
owner requests D1–D7 are in Chatom's existing integration plan. R9 needs actual
Files/community object display/revoke authority; R12 has three publishers but no
real declared subscriber/consumer ACK. Trusted assistant/session/source/disclosure
binding, other typed owner grants, composite cleanup/policy/copy/key/backup receipts
and published voice evidence/safe live resources remain owner dependencies.
AI/Commerce upstreams and broadcast transport stay explicit boundary fixtures.
This is a headless port proof, not a new Messenger business HTTP API or production
activation. Continue ready work under the same task when those resources arrive.

Historical checkpoints follow; their per-slice next actions are not a work queue.

Previous class-channel student admission slice, 2026-11-01: **52 tests / 1167 assertions /
0 skips**, 11 existing files deferred, canonical `profile/host-cc79c0a104fe.json`
in Chatom `var/quality/ai-transcript-class-admission-20261101`. Two profile runtime
classes now check active class/current manager and teaching/exact student enrollment
before add/noop/re-add, independently of the adult-child gate. Thirteen gaps were
reproduced with actual minor/adult owner facts. Refusals preserve exact native/
owning state; current recovery, foreign class/school, HTTP outages and SQL rollback
pass. Enrollment stimuli use the existing guarded owner fixture; lifecycle and
age attestation are not qualified. No new HTTP/business contract or runtime guard.

The canonical selector is 25 new cases plus 27 affected regressions; historical
full 92/1947 is not rerun and no full 117-case profile result is assigned. Pint,
max PHPStan two runtime classes and contracts check/export pass; 15 inventories,
30 guards, 20 ordinary inputs and five indices match. All edits stay in this
profile. Bootstrap class roster and general OwnClassOnly outside class admission,
concurrent/distributed revoke, platform/alias/multi-space and full parent/staff/
club/moderation remain open. Subscribers stay empty, no consumer ACK; full
R1–R12/I5.3 NOT ACCEPTED, aggregates unassigned. A next bootstrap slice needs fresh
prepare/install and independent proof. Earlier results below are historical.

Latest current member admission slice, 2026-11-01: **92 / 1947 / 0 skips**,
11 existing files deferred, canonical `profile/host-477425ae851a.json` in Chatom evidence
`var/quality/ai-transcript-admission-20261101`. Three profile runtime classes now
require a fresh existing identity.principal.resolve target read before add/noop/
re-add. Six blocked/erased-target gaps were reproduced; 24 new cases prove current
actor/target School and Identity checks, native permission, policy revoke, foreign
school, owner HTTP outage and exact absence of native/owning effects on denial.
Pint, max PHPStan and contracts check/export pass; 15 inventories, 30 overlay guards,
20 ordinary inputs and five indices match. All changes remain in this profile.

This is sequential default-space school/group admission, with in-process port
calls and synthetic owner state stimuli. Concurrent admission/distributed revoke,
new platform/alias/multi-space and full class/club/parent/staff/moderation policies
remain unqualified. Three publisher events still have no subscriber; consumer ACK
and aggregate gates stay unassigned, full R1–R12/I5.3 NOT ACCEPTED. Historical counts
below are separate runs. A later class-channel slice requires fresh prepare/install.

Latest ChannelCreated / MemberAdded publisher slice, 2026-11-01: **68 tests /
1471 assertions / 0 skipped**, 11 existing files deferred. Existing native consumer
now maps channel.created and member.added through actual MessengerEvents/bus/
registry/OutboxWriter. Synchronous owning provisioning binds ChannelMeta before
bootstrap facts, on the same transaction; native channels outside that call stay
unowned. Scoped native identity, kind from metadata, initiator/target distinction,
replay/conflict, unchanged add, remove/re-add and real SQL rollback of each new
publisher pass. No new native API/table/journal/scheduler is added.

Actual Relay producer denial/retry and worker exit74/restart are independently
proved for these mappings. All three publisher events have zero declared
subscribers; actual catalog/delivery/inbox checks assign no consumer ACK. The
Social BridgeInbox stub and ordinary public wire event declarations stay unchanged.
Pint, PHPStan max four changed runtime classes and contracts check/export pass.
New Chatom evidence: `var/quality/ai-transcript-publishers-20261101`, final
`profile/host-79cc78816624.json`; 15 package inventories/metadata match, 30 overlay
guards and 20 ordinary app inputs match, all five indices preserved. Full
R1–R12/I5.3 and consumer/host/live aggregate gates remain open.

The first focused run exposed a test table-name error; the first full run exposed
a guarded raw metadata read, a shared direct fixture and the Relay's 100-row page.
Tests now use owning models, fresh rollback channels and bounded actual relay
pages. Runtime guards/roles are unchanged. Older results below are historical.
Future slices require a fresh output and prepare/install, including after cleanup.
Next independent host work can verify add/re-add admission and current revocation
through existing real Identity/School/native paths; do not invent subscribers.


Previous MessageSent publisher slice, 2026-11-01: **58 tests / 1209 assertions /
0 skipped**, 11 existing files deferred. The opt-in NativeMessengerEvents consumer
uses the actual MessengerEvents/LocalEventBus/registry/OutboxWriter and writes one
ref-only carrier event in the native transaction. Stable scope/space/native UUID7
identity, replay/conflict, actual SQL rollback and ordinary/held-release sender
bindings pass. Owner timestamps are normalized to their existing second precision.

Actual owner Relay publishes under community_runtime through integration.appendevt.
Producer permission denial/retry and a fresh worker exit74 after publication commit
before ACK recover without duplicates. The registry has no MessageSent subscribers:
zero delivery/inbox records are explicitly observed. Publication is not consumer
ACK, and no Social/Notifications subscriber or public wire event API is invented.
Only MessageSent is mapped; ChannelCreated/MemberAdded and the complete bridge
remain open. The existing Social BridgeInbox stub is untouched.

New evidence: `var/quality/ai-transcript-events-20261101` in Chatom, especially
`profile/host-30bb3462648f.json`, `installed-final.json`, `owner-apps-final.json`
(15 first-party packages including kernel/outbox), selected PLAN2 source inventory,
preservation/normal/guard files and Pint/PHPStan/contracts logs. Full R1–R12/I5.3
remain NOT ACCEPTED and all aggregate gates are unassigned. Prior counts below
remain historical; do not sum runs.

After the separate owner-requested cleanup, older extracted profile vendors are
stored in verified archives under Chatom `var/archives/cleanup-20261101`; its README
maps restore paths. This new events profile was freshly prepared/installed and
retains its extracted vendor. Future slices still need fresh output/install.

Latest held-release slice, 2026-11-01: **52 tests / 1075 assertions / 0 skipped**,
11 existing files deferred. All changes remain in this profile, including the
guarded community service consumes declaration for `moderation.prescreen.status`.
Ordinary sources/providers/locks/vendors and the service manifest remain unchanged.

The existing owning held table now binds school, immutable source fingerprint,
prescreen/report IDs and a stable native client key (including keyless proposals).
Actual HttpHeldMessageReports opens the report in Moderation. ReleaseHeldMessage
reloads the stored proposal, checks current principal/School/native moderation
permission and the real scoped prescreen status, then publishes the original
sender/body through public Chatom operations. Native message/receipt/outbox and
the released row/reviewer commit together. SQL guards retain immutable binding
and released evidence. Legacy unbound rows require reconciliation; keyed held
proposals retain the owning table's 100-byte limit.

Proofs cover duplicate hold/release, forged model attributes, current revoke/
outage/self/cross-school/blocked refusal, SQL rollback and a real worker exit73
after commit before ACK. A fresh worker under community_runtime replays the same
ref after owner restart. Native relay retry with the failing transport fixture
keeps one canonical publication. The Moderation verdict stays held; resolveHeld
mapping is not used as release authority. Only original-body human approval is
qualified here, not generic async/rewritten resolution or complete moderation
workflows. Remote policy freshness is preflight, not distributed SQL atomicity.

New Chatom evidence: `var/quality/ai-transcript-held-20261101`, particularly
`acceptance.json`, `profile/host-f658035351d8.json`, `installed-final.json`,
`owner-apps-final.json`, `selected-plan2-source.json`, `preservation-final.json`
and `normal-final.json`. Pint, PHPStan max runtime and contracts check/export pass.
The optional Chatom-configured Rector dry-run retains five style/type proposals;
a clean Rector/aggregate gate is not claimed. Exact installed dependency inventory
includes owner 0010/0011; no PLAN2 Effects/operator/delivery deliverable is accepted.
Later owner source drift is retained separately.

The next independent slice is the owning MessengerEvents bridge and actual
recipient/inbox receipts. Native held release does not prove their publication
or consumption. AI/Commerce upstream and failing transport remain fixtures;
full R1–R12/I5.3 stay NOT ACCEPTED and aggregate gates remain unassigned.

Earlier prescreen/School/principal counts below are historical snapshots.

Latest prescreen slice, 2026-11-01: **37 tests / 748 assertions / 0 skipped**, 11
existing files deferred. `CandidatePrescreen` is removed. The ordinary
HttpPrescreenGate uses the real Moderation HTTP app, decision/held SQL, mapper,
audit and alert outbox under `moderation_runtime`. Only its upstream AgentRunner
and Commerce EntitlementPort remain named synthetic test boundaries. No live
model/Commerce or PLAN2 generation loop is invoked.

The driver now sends the existing contract's `school_messenger` surface. Two
guarded owning event JSON overlays admit that same value in
`moderation.provider.unconfigured`; validation and all previous enum values are
preserved. Moderation uses an isolated dependency vendor/manifest/lock under
the output's `moderation/`, so its ordinary vendor, provider, lock and registry
retain their bytes. Prepare/install a fresh output before using the current
runner; old evidence profiles are historical inputs. `--filter=<regex>` optionally
narrows reproduction through the canonical tools/bin/test entrypoint; the default
remains the complete TranscriptCandidateProfileTest.

Actual checks cover immutable rewritten replay after owner restart, retained
held/rejected refusal, atomic custody plus alert for unavailable upstream,
Moderation outage and school-scoped verdicts. A changed fixture answer cannot
release a stored refusal. Durable held release, owning MessengerEvents bridge,
Notifications delivery, Files/display/erasure and complete R1–R12 remain open.
Full I5.3 is NOT ACCEPTED, and aggregate gates are unassigned.

New Chatom evidence: `var/quality/ai-transcript-prescreen-20261101`:
`host-final.log`, `profile/host-47ff701a452d.json`, `installed-final.json`,
`owner-apps-final.json` (13 packages), normal/preservation hash files,
`phpstan-runtime.log`, `pint-final.log`, `contracts-check.log` and
`contracts-export-check.log`. The next independent host task is stable held-store
identity and authorized release/retry/restart through owning Messenger paths.

PLAN2 changed concurrently after dependency selection. `selected-plan2-source.json`
pins the tested runtime inventory and independent owner-source hashes. Later
Effects/0010 additions remain unqualified; the final receipt does not qualify the
latest complete PLAN2 tree. Source drift is retained in the parity and
preservation evidence rather than overwritten.

Earlier School/principal slices and the 2026-10-31 snapshot follow as history.

Latest School slice, 2026-11-01: **31 tests / 586 assertions / 0 skipped**, 11
existing files deferred. `CandidateMemberships` is removed. Ordinary
HttpSchoolCoreReaders/HttpClubReaders use the actual School app under
`school_runtime`; Identity validation/guardianship/age use actual Identity HTTP.
The canonical runner provisions both owner apps and six synthetic accounts.
Owner data fixtures are mounted only over small test fixture directories.

The same native port refuses real membership, teaching and leadership revokes,
foreign class/club scope, pending club membership, unverified club leadership and
School HTTP outage. A parent relationship permits an allowed own-child
conversation, grants no access to the child's private teacher history without
membership, and is rechecked after revoke. These are real owner reads with
synthetic owning data; vetting/enrollment/lifecycle workflows are not qualified.
No new runtime PHP or ordinary provider/lock combination changed.

New evidence in Chatom: `var/quality/ai-transcript-school-20261101`, including
`host-final.log`, `profile/host-8cb5b3f0bab2.json`, `installed-final.json`,
`owner-apps-final.json` (12 packages across community and owners),
`preservation-final.json`, `pint-final.log` and `unchanged-runtime.json`. Prior
runtime PHPStan was not repeated because its source hashes are unchanged.
The next independent slice is actual Moderation prescreen. Prescreen and the
failing broadcast transport remain fixtures; held release, Files/display/erasure,
full parent audit/direct teacher-child routing and full R1–R12/I5.3 remain open.
No aggregate gate or end-to-end Messenger HTTP qualification is assigned.

The earlier principal slice and 2026-10-31 snapshot follow as historical evidence.

Latest bounded result, 2026-11-01: **24 tests / 314 assertions / 0 skipped**;
11 existing test files remain deferred. The directory fixture is replaced by
`HttpPrincipalDirectory` in the candidate overlay. It uses the actual Identity
HTTP application, PrincipalClient/WireClient and current owner validation under
`identity_runtime`. Community still has no Identity table access. The same port
refuses revoked/expired credentials and sessions, changed revisions, blocked,
deleted and merged accounts, forged/missing/wrong-audience credentials and an
actual Identity HTTP outage. Merge uses a separate synthetic account; its immutable
alias evidence is never reversed. The runner mounts the owner test fixture directory
and declares Identity as a runtime app. Ordinary source/providers remain unchanged.

These checks issue credentials from synthetic owner login sessions; cookie login
and the actual merge/erasure workflows are not qualified. School ports, prescreen
and failing broadcast transport remain fixtures. Messenger operations are
in-process calls, not end-to-end Messenger HTTP acceptance. Child/parent, club and
unverified staff cases remain open. Full R1–R12/I5.3 and aggregate gates stay open.

New evidence in Chatom: `var/quality/ai-transcript-principal-20261101`, including
`host-final.log`, `profile/host-43773596238e.json`, `installed-final.json` (eight
packages), `preservation-final.json`, `normal-community.json`, `pint-final.log`
and `phpstan-php85.log`. The historical 2026-10-31 snapshot below is preserved.
The next independent host slice is real School owner adapters, then prescreen.

This opt-in profile installs the current Chatom and PLAN2 packages into a separate
Composer vendor, then mounts them over the **actual community application** for
selected host checks. It creates no checkout or project copy. The ordinary
community composer.json, lock, vendor, providers and private package pins stay in
place. No production activation is implied.

Run from Edufy, using an absolute empty evidence directory:

```bash
python3 tools/profiles/chatom-transcript/run.py prepare --chatom /path/to/chatom --agentools /path/to/agentools --output /path/to/evidence/profile
python3 tools/profiles/chatom-transcript/run.py install --chatom /path/to/chatom --agentools /path/to/agentools --output /path/to/evidence/profile
python3 tools/profiles/chatom-transcript/run.py test --chatom /path/to/chatom --agentools /path/to/agentools --output /path/to/evidence/profile
```

The test action uses the existing `tools/bin/test module Messenger --suite
integration --filter=TranscriptCandidateProfileTest`, the guarded run database
and storage, and a fresh private PostgreSQL 17 network/container. Subnet overlap
is checked before creation (`--subnet` chooses another private /28). Only resources
labelled with this invocation's random identity are cleaned. No dev `.env`, live
provider or production database is used. `commands-*.json` and `host-*.json` in the
evidence directory preserve commands and the runner receipt.

The directory mount selects this profile's test file together with the existing
test inventory. A ledger overlay
adds that file as runnable with no dependency exemption; existing ledger statuses
are copied unchanged. The normal ledger and suite selectors are not weakened.
The installed path packages are Composer mirrors, not production PSR-4 overrides.
The real runner's vendor preflight verifies lock metadata and refreshes local path
sources. Record independent runtime file hashes too: Composer path references are
not source tree/Git commit digests.

The root uses `axiomasoft/chatom: dev-main as 1.0.0` because Messenger currently
requires `dev-main`, while the candidate transcript adapter requires `^1.0`.
This is an explicit local test alias, not a release/version compatibility claim.
Laravel 13.35.0 and Opis 2.6.0 are pinned in this profile. The host checks in this profile cover PostgreSQL 17. Edufy qualifies PostgreSQL 19
through its service suites.

The passing checks cover installed class origins, a pre-delivery schema prefix
upgraded to the candidate, schema doctor, rollback/reapply and the adapter
component's guarded uninstall. They use an empty synthetic baseline, not a
deployed-data migration. Core uninstall remains subject to its registered
component dependency guard.

The disabled driver reports `CapabilityUnavailable`. Its implementation and opt-in
provider now belong to the ordinary Messenger source. The remaining overlays are
test-only owner fixtures and qualification configuration, with exact base/candidate
hashes in `overlays/manifest.json`. The runner verifies those guards before mounting
its invocation's inputs. The owning adapter uses public Chatom APIs; enabling it
requires the explicit configuration described above and a qualified composition.

Final isolated result on 2026-10-31: **11 tests / 89 assertions / 0 skipped** via
the canonical runner. Eleven pre-existing deferred test files remain deferred.
Two cases cover tuple/schema/disabled readiness; nine exercise the owning native
MessengerPort: principal IDs and strict receipts, school isolation, current
membership/policy denial, native cursor pagination, prescreen publication refusal,
school-bound direct identity, moderator hide, SQL rollback and realtime retry.
Native moderation and its local record commit together; repeated hide preserves
the revision. Tests assert actual driver/class origins despite the runner's
initial default fake-driver environment recorded before test composition.

The tests use real community and Identity schemas, owner runtime roles and real
Identity K1 canonical accounts. Actual PrincipalGuard/OnlinePrincipalResolver run,
but **PrincipalDirectory, School ports, prescreen and failing broadcast transport
are explicit boundary fixtures**. Local community capability availability is
overlaid only for exercised owning methods; the normal catalog is unchanged.
Neither authenticated Identity HTTP nor real School/prescreen service integration
is qualified. Child/parent, clubs and unverified staff combinations remain unproven.

This is **bounded candidate evidence, not positive R1–R12 acceptance**. Files
display grants, subject bindings and assistant/source mappings refuse unsupported
paths; erasure reports `implemented=false`. Durable held-message release, the
owning MessengerEvents bridge, deployment retention/cleanup and live voice remain
open. Legacy direct rows require reconciliation before new direct identity is
created. Full I5.3 remains NOT ACCEPTED; consumer/host/live aggregate gates are
unassigned. PLAN2 overlap stays with its owner; this profile does not resume
TARGET-ARCH closure or PLAN6/P6.4.

Final evidence in Chatom: `var/quality/ai-transcript-edufy-20261031/host-final.log`,
`profile/host-b06d74c95e6b.json`, `installed-final.json`, `preservation-final.json`,
`pint-final.log`, `phpstan-final.log`. Commands are in the profile's per-run JSON.

## Generated output lifetime

Every action now removes its materialized runtime in a top-level `finally`, including
early preparation and installer failures. This removes root `vendor/`, the copied
`moderation/`, `files/`, `ai/`, `commerce/`, `platform/`, `content/` trees and `inputs/`.
Direct output receipts, logs and overlay hashes remain. Owner Composer manifests
and locks are kept byte-for-byte as root `profile-<owner>-composer.*` files; a cleanup
receipt records their hashes and the installed Composer metadata hashes before removal.

The existing `prepare`, `install`, `test` commands remain usable. `test` restores
compact manifests and invokes the same native preparation/installation actions when
their runtime was cleaned. Output ownership, repository-path and symlink guards
restrict deletion to the disposable profile. There is no default retained vendor or
backup archive. These filesystem lifecycle checks use no host or live authority:

```sh
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s tools/profiles/chatom-transcript -p test_runner_cleanup.py -v
```
