# A2 academy — Clubs detail for independent review

2026-10-09. **Material corrections prepared; independent re-review pending; no implementation grant.** This lane owns Clubs
and the academy fragment only after independent detail review and root grant.
Current correction edits are this document and `artifacts/A2/academy-detail-correction/**`;
disposable tooling output is `storage/hybrid/academy-detail-correction/**`. Original
`academy-detail` capture inputs and independent `academy-detail-review` receipts are preserved. Cwd and Git root were
verified as `/home/vostrikov/projects/edufy`. No product source changed, no
commit/push, application DB, `.env`, other project, skill or global Docker
operation was used. Common bootstrap/Kernel/contracts/Composer/manifests remain
root-owned. Existing unrelated worktree changes are preserved.

Authority: current status/handoff/fourth checkpoint, Freeze 1, R1,
`A2-batches-draft.md` §§5/7, five source-closure criteria in
`A2-bootstrap-review.md`, academy prompt and `waves/C-domains.md` C3. Academy
has one owning module and exactly four declared roles: http, worker, scheduler,
console. Academy membership is not school enrollment. External clubs must
remain possible without a fake school or mandatory Social.

## Inspected facts and evidence

Reproducible `artifacts/A2/academy-detail/capture.py` captures **98 current
Clubs PHP files** (72 src,16 database,10 tests), exact byte hashes and lexical
imports, plus only Clubs-source/consumer A1 IDs: **114 registration candidates,
331 code links,201 data links**. Original source lines, hashes and target
classification remain in the three `a1-*.json` artifacts. These are planning
inventory, not AST/site completeness or acceptance. Tests/factories/migrations
are included here; the final owner artifact must inventory every actually
shipped PHP file, including framework/packages/Kernel/contracts and zero-site
files, and separately record excluded test inputs.

`ClubsServiceProvider` currently binds seven contracts with original scope:
ClubVettingProcess, ClubLeadership, ClubMembershipReader,
ClubVettingAudienceReader, ClubMembershipService, ClubScheduleWriter,
ClubAttendanceWriter. It registers three commands, one expiry schedule,
two FSM subjects (`club_vetting`, `club`), three creation factories,
ClubStaffVerification attachment visibility, two erasure contours and
ConnectionEstablished -> local ClubMembershipWriteGuard. Migration directory
registration exists; optional `routes.php` does not. There are no Clubs HTTP
controllers/routes, Gate policy registration, morph registration, category
helper invocation or framework queue jobs in this provider. Preserve absent
surfaces as absent; do not invent endpoints/jobs to satisfy a probe.

`MaterializeClubSessionsJob` is a readonly service exposing `materialize()`,
not ShouldQueue/Dispatchable. `SchoolEnrollmentClosedListener` is named by
local `resources/events-registry.json`, but this provider does not bind it to
the framework event dispatcher. Five producer event classes and the consumer
handler exist; their subscriber `notify.route_event` is foreign and pending.
`RegisterCategories` is a shipped helper implementing a foreign interface;
its registration is not executed by Clubs provider. Root console contains no
Clubs task. The only actual schedule is expiry every minute with
withoutOverlapping; materialization has no implicit daily schedule.

Both FSMs have no constructor and already defer collaborators to callbacks.
The target PHP 8.5.8 standalone topology probe constructed **18 ordinary
transitions and three creation transitions: 63 business callback instances**
(guard/policy/action per transition), plus three provider creation factories.
This is Clubs' count, not Government's 47. The probe executed no callbacks,
provider, Composer or Laravel boot. Receipt/stdout/stderr and runner hash are
in `topology-target-*`; target image is
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
readonly checkout/network none, bounded output, helper-owned cleanup.

Current academy fragment contains only provider/migration records and generic
unavailable academy.business. It does not yet describe the actual registrations.
Actual role record totals must be derived by compiler/trace after implementation;
A1 counts and 63 callback count are different units and must not become a
fabricated registration total.

## Concrete implementation after review and root grant

1. Keep the real ClubsServiceProvider invocation. Use RuntimeSelection for
   scheduler-only expiry schedule and console-only migration directory.
   Three real command classes stay admitted in console and scheduler so the
   scheduled expiry can be resolved; http/worker contain none of them.
   Replace registration-time StateMachinePort/AttachableRegistry/
   DataLifecycleRegistry resolution with exact Kernel StateMachineRegistrar,
   AttachmentRegistrar and LifecycleRegistrar. Preserve both subject names,
   model classes, all edge names/from/to and three factories from the single
   existing PHP definitions. Retain both contours, all seven contour models
   and exact retention text; both erasure handlers are local no-query retain
   decisions and remain active. Attachment descriptor registration stays
   local; invoking its visibility factory is separately pending.

2. Retain seven binding sites and original scoped/bind lifetime. Add local
   `Infrastructure/Composition/AcademyAdmission.php` and finite operation map
   `AcademyOperations.php` using existing CompositionManifest::requireCapability.
   Record abstract and concrete resolution targets explicitly; global
   beforeResolving admission must precede Laravel's typed callback reflection
   for pending targets. Local ClubLeadershipReader,
   ClubMembershipEloquentReader, ClubVettingAudienceReaderImpl,
   ApprovedClubVerificationReader, ClubMembershipWriteGuard,
   Open/CloseScheduleRow, ScheduleOverlapPredicate, SessionUpsert,
   PlannedSessionReconciliation and local detectors remain constructible.
   Their own SQL methods are local except audience recipientIds reviewer-dependent
   branches, which require pre-query admission as specified in AC-D2 below.
   Construction and boot proof execute no SQL.
   Preserve CancelSession/HoldSession and vetted leadership checks. Avoid
   blocking all Clubs code behind academy.business.

3. Apply the finite AC-D3 constructor table below to all 18 existing constructor
   targets in the 33-path prospective scope, plus all real command handle
   collaborators. Default actual-type/Closure/null parameters preserve original
   names and make build/direct-new paths inert even under bound contracts.
   Require capability inside pending methods before collaborator resolution or
   effects; preserve pure/local branches. Global beforeResolving alone is
   insufficient. Actual default make/build/new/call and supplied named method
   probes are required; the parameter-shape prototype is only supporting
   framework evidence.

4. Invoke all **63 stored FSM callback instances** and all three creation
   factories, tracking each by subject/edge/role rather than representative
   methods. There are no dynamic targets/carriers in these Clubs definitions.
   Guard invokedByMembershipService stays local for reject/withdraw/leave/
   remove/close; club.activate requires settings/age/parent admission before
   its first Club lock/query. club.request guard keeps local invalid-payload
   denial and local duplicate/active-club rule. Membership request policy
   admits parent/settings before its first parent lookup; applicant retains
   self-actor success locally and admits parent lookup only on that branch.
   Leader policy stays the local vetted ClubLeadership rule; close policy
   retains actorId===null. Every membership action and writer public operation
   requiring FSM/event/audit admits before query/transaction/date work.

   Vetting creation guard remains UUID validation; fastTrack guard admits
   school sanctions before resolving TeachingSanctionReader/SanctionGate.
   Approval guard admits teaching sanctions before ClubStaff query. Verdict,
   generation, heldCase and reason guards remain local pure checks, as do
   default-true guards. Six system policy instances and two applicant policy
   instances retain current actor/tenant and local SQL semantics; three
   reviewer plus revoke moderator policy instances admit Identity/school
   authority before the initial staff query. Creation policy retains its
   local actor/club existence rule. All 12 ordinary vetting actions plus
   submit/fastTrack actions remain unavailable before local mutation,
   EventBus or Files/prescreen effects. Keep request generation, held-case
   matching, non-self-review, school equality, incomplete prescreen never
   granting approval, verified leader pointers and withdrawals unchanged.

   Local SQL-bearing callbacks are not falsely labeled zero-I/O pure. No-DB
   tests use genuine local denial branches or assert a DB trap when a local
   query is intentionally reached; component DB scenarios remain C3/A5.
   Callback outcome ledger records local, branch-pending and pending, without
   inventing a misleading single local/pending aggregate for branch policies.

5. Add admission at actual command bodies before Laravel resolves foreign
   handle arguments: use optional dependencies and first admission, then
   resolve admitted collaborators. Materialize and expiry commands remain
   real registered classes with current signatures/options/output intent;
   manifest them active while their operation is unavailable. RunClubDetectors
   must admit its aggregate operation before the first of its nine findings
   performs any query. Preserve local detector implementations and do not
   suppress their registrations. Direct MinorWithoutParentApprovalDetector,
   SessionOnExcludedDayDetector, OrphanSchoolMembershipDetector methods admit
   before now()/SQL: they currently join `users`, `org_calendar_days`,
   `idt_school_enrollments`. No cross-owner SQL is allowed to run. The other
   five detector classes (six methods) retain local queries.

6. MaterializeClubSessionsJob::materialize, CreateAdHocSession::create,
   MarkAttendance::mark and their direct concrete container paths admit
   before transaction/query/model/date work. Preserve interval generation,
   idempotent upsert, held-session protection and stale planned-session
   reconciliation. LessonOverlapCheck::check admits before SettingsPort,
   Journal reader and audit; CalendarFilter admits only when followSchoolCalendar
   is true, keeping false -> false local. SchoolOrg SchoolReader timezone and
   calendar data, Journal interval outcomes and Identity audience are public
   remote seams, not permission to load foreign providers. Off/warn/block/
   unavailable behavior and external not_applicable remain in existing code
   for C3 integration; A2 does not silently convert unavailable to clear.

7. Keep ClubAttendancePolicy's local tenant/participant/leader checks.
   School-dependent authorization must admit before initial local query when
   school facts/timezone are needed; default DI must not resolve SchoolReader
   or Identity readers. External club branch continues to use platform
   timezone and local leader logic; no fake school is created. Files
   ClubVerificationAttachable declaration uses the already exported five
   exact Files declarations; factory/canView/canAttach admit before policy
   resolution or verification query where dependency execution is pending.
   canPublish stays false locally. ClubVettingProcessHandler admits before
   staff creation/locking/files replacement/startPrescreen/fire/emit; do not
   let its catch(Throwable) translate CapabilityUnavailable into incomplete
   success. IsMinorStudent must likewise let named unavailable escape before
   its existing conservative catch handling.

8. Keep ConnectionEstablished -> supplied connection -> beforeExecuting
   local guard. No DB::connection at boot. Attach once per connection, and
   handle any already-created manager connections without creating one.
   Preserve raw-SQL denial, ORM saving/deleting guard, membership writer
   backtrace exceptions, NamedStateMachine writeStatus exception and
   testing-only Factory insertion exception. No broad academy SQL exemption.

9. Register exact local event schema descriptors/consumer handler mapping
   only through existing admitted local registry API, if available; no
   EventRegistry global scan or reflection of Notifications handlers.
   Otherwise explicit unresolved registry dependency remains visible and
   blocks claiming this surface complete. SchoolEnrollmentClosedListener
   default resolve and handle admit delivery before membership close query;
   event name/version/school/student validation stays present. Test both
   actual registered consumer seam (once supplied) and direct handle; a JSON
   handler name alone does not prove a registered runtime entrypoint.
   RegisterCategories execution remains Notifications-owned unavailable;
   preserve the existing clubs/InApp category definition.

10. Retain migration directory registration without DDL. Enumerate all nine
    up/down pairs using AC-D1 below: seven cross-owner migration units (including
    literal foreign-FK staff verifications) require admission at both bodies'
    entry before any effect; two own-only units remain local direct DDL with
    explicit effect-trap probes. The common framework migrate preconnection
    admission applies separately to all nine and is still a root dependency.
    Preserve original FKs/A1 data IDs for A3/C3; no silent FK redesign or
    foreign FQN allowlist.

## Named pending operations and boundaries

Each operation below receives separate capability owner/reason in the academy
fragment and source-backed mapping to actual method/record/case. Existing
generic academy.business may remain readiness metadata but proves none of them.

| Capability family | Owner and reason | Actual surfaces |
| --- | --- | --- |
| academy.membership.execute | platform, B4 FSM/event/audit protocol pending | ClubMembershipService/Writer public methods and seven actions; listener close |
| academy.membership.parent_relationship | identity, B2 parent relationship/age pending | request/applicant parent branches, activate guard, IsMinorStudent, recordParentApproval |
| academy.membership.settings | platform, B4 settings protocol pending | enrollment/self-enroll settings |
| academy.vetting.execute | platform, B4 FSM/event protocol pending | ClubVettingProcess/Handler methods and 14 actions |
| academy.vetting.school_sanctions | school, C1 sanctions/approved teacher verification pending | fastTrack/approval guards and teacher reuse |
| academy.vetting.review_authority | identity, B2 scoped authorization pending | reviewer/moderator/reviewerIds and recipientIds finite reviewer branches |
| academy.vetting.prescreen | school, C1 prescreen boundary pending | startPrescreen and moderation resolution |
| academy.files.verification_visibility / replacement | files, B3/K2 execution pending | attachment factory, canView/canAttach, submit/resubmit replacement |
| academy.sessions.materialize / ad_hoc / attendance | school, C1 interval/calendar/audience pending | real command/service/attendance writer paths |
| academy.sessions.lesson_overlap / calendar | school, C1 schedule source pending | LessonOverlapCheck/CalendarFilter |
| academy.vetting.expire_holds | platform, B4 settings/school-directory pending | expiry command and scheduler invocation |
| academy.detectors.run / parent_age / school_calendar / school_enrollment | identity or school as applicable, B2/C1 remote facts pending | aggregate command and three foreign-SQL detectors |
| academy.events.school_enrollment_closed / notifications_category | school or notifications, B1/B5 delivery/catalog protocol pending | consumer listener and category helper |
| academy.migrations.cross_owner_fk | academy, A3 schema reconstruction pending | seven migration units / 14 direct up/down bodies; distinct framework migrate gate for all nine |
| academy.commerce.entitlement | commerce, C4 paid club protocol pending | readiness only: no current paid execution entrypoint exists |

Do not manufacture a Commerce executable seam: is_paid is currently a local
model flag and no commerce source call exists in Clubs. Optional Social remains
catalog dependency, not executable boot dependency. These readiness flags do
not imply a successful remote operation or full C3 business acceptance.

## Exact common dependency request

Kernel49 and the five Files declarations already exist physically; no repeat
extraction or broad exports are requested. Remove Files AttachableRegistry
registration resolution in favor of Kernel AttachmentRegistrar. Missing foreign
constructor types must follow the explicit lazy policy below, not a namespace
allowlist.

The original RegisterCategories interface gap was reviewed independently by
Notifications. During this correction root implemented the exact six pure
declaration exports under packages/contracts/notifications/src/, preserving
bytes and FQNs; separate common extraction implementation review is pending.
Historical declaration-gap.json remains unchanged and the correction compares
its original source hashes with root destination bytes. Root also moved School
TransferNotifier; contracts now23 (root report), Kernel49 unchanged. This is
root work, not an Academy lease or whole-source acceptance. Keep wire_ready=false;
no executable Notifications registry/provider export. RegisterCategories keeps
implements CategoryRegistrar and its existing clubs/InApp definition.

Common local event-registry/consumer API and framework migrate entrypoint
admission are exact integration dependencies; no root files are leased here.
Complete source closure also depends on accepted revised SL-D1 startup/harness;
the owner cannot replace that with raw scanner PASS or startup claims.

## Implementation verification contract

Build a fresh isolated academy Composer projection from the current lock and
accepted package inputs after implementation, foreign Modules physically
absent. Four fresh target PHP processes boot the real provider for http,
worker,scheduler,console. Capture actual provider register/boot, binding scopes
and origin, command loader, schedule expression/mutex, FSM snapshot/factories,
attachment/lifecycle snapshots, connection listener, migration paths, event
registry where provided, declared classes/included files and autoload attempts.
Use real Kernel registrars; no fake local DTO snapshots masquerading as trace.
Unsafe local SQL services remain unresolved by boot receipt; constructing a
query-free local reader does not prove its SQL behavior.

Exercise real registered command paths, abstract/concrete/default/actual-alias make,
public build, default direct new, optional-argument call and supplied named direct methods,
all stored callback instances and direct pending methods. Trap DB/network/
dispatch; retain counts for foreign constructor/callback/serialize/unserialize/
failed effects. Foreign User/School/Room/Journal/Notifications providers and
executable classes must fail Composer findFile, class_exists and filesystem
lookup. Test branch-local callbacks with no fake foreign facts; local query
methods have explicit unresolved behavior evidence rather than fake DB rows.
Clubs has no queue failure/retry/sync surface; if implementation introduces any,
add Worker exhaustion/SyncQueue/unserialize/failed negatives before acceptance.

Mutations must reject missing source/site/A1 disposition/callback/case/proof,
stale provider/FSM/helper bytes, wrong capability owner/reason, effect>0,
foreign declaration injection and off-role command/schedule/migration leakage.
Probe actual pending outcome envelope, not direct requireCapability alone or
an UnavailableCommand substitute. A full projected AST inventory is still
pending: classify every syntactic site as declaration/boot/active/nonloading/
admitted body with scanner hash and stable span; unknown/dynamic fails closed.
The subject fingerprint is noncyclic (source/classmap/packages/selected process
before proof), final receipt hashes proof separately.

Business preservation review compares unchanged edge topology, scope lifetimes,
tenant checks and finally cleanup, parent/leader/non-self authority rules,
retention text and write guards. No DB tests run in this no-DB lane. Original
INV-01/07/09/85–90 SQL scenarios remain for isolated A5/C3, not acceptance by
fixtures containing foreign ORM. Root owns final integration/cached comparisons,
15 artifact trees and 112 boots. Four cold owner receipts alone cannot close A2.

Commands actually executed: cwd/Git root/read-only source and targeted rg
inspection; `python3 .../academy-detail/capture.py` exit 0; guarded target_php
standalone `topology-probe.php` exit 0 (PHP8.5.8,63 closures,0 callbacks).
No fresh Composer projection, provider invocation, cold/cached role boot or
pending-entrypoint harness has run yet. No failed runtime command is hidden.
The nonexistent guessed `scripts/hybrid/target-php.py` was a read-only path
lookup; actual target helper is artifacts.py::target_php.

Independent review request: challenge each branch's earliest effect and DI
alternate, exact63 callback coverage, notification declaration decision,
foreign-SQL detectors and migration integration, local behavior preservation,
and the distinction between topology evidence and actual closed-source boots.

## Material correction AC-D1–D3 (2026-10-09; independent re-review required)

This amendment replaces the earlier six-migration policy, the assumption that
audience SQL is uniformly local, and the incomplete constructor/probe policy.
It changes implementation requirements, without changing production source.
The prior RED review and its capture inputs remain intact. The correction lease
is only this detail plus `artifacts/A2/academy-detail-correction/**` and ignored
`storage/hybrid/academy-detail-correction/**`. The 33 prospective source paths
below are a review proposal; root alone may grant an exact implementation lease.
All 15 owner source statuses stay pending and A2 stays in progress.

### AC-D1: every migration body has an explicit policy

Paths below are relative to `Modules/Clubs/database/migrations/`. All original
FKs, check constraints, temporal keys and A1 data IDs remain unchanged.
Cross-owner creation migrations have **14 pending bodies**: both `up()` and
`down()` require `academy.migrations.cross_owner_fk` (academy, A3 schema
reconstruction pending) before the first Schema/DB call, model construction,
table helper invocation or closure evaluation. This is a symmetric rollback
policy: even local-table drops in these seven `down()` bodies remain pending
until the whole cross-owner migration unit has an accepted A3 disposition.

| File | Cross-owner references | up() first effect | down() first effect | Direct-body disposition |
| --- | --- | --- | --- | --- |
| 2026_09_15_010000_create_org_clubs_table.php | School model | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_010010_create_org_club_staff_table.php | User, School models | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_010020_create_org_club_members_table.php | User, School models | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_010030_create_org_club_schedules_table.php | School, Room models | DB::statement (extension) | Schema::dropIfExists | both pending |
| 2026_09_15_010040_create_org_club_sessions_table.php | School, Room models | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_010050_create_org_club_attendance_table.php | User, School models | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_020000_create_org_club_staff_verifications_table.php | literal org_schools, users, idt_staff_verifications FKs | Schema::create | Schema::dropIfExists | both pending |
| 2026_09_15_020010_add_verification_id_to_org_club_staff_table.php | own composite verification FK only | Schema::table | Schema::table | both local DDL, DB effects permitted only in schema execution |
| 2026_09_15_030000_add_temporal_key_to_org_club_schedules.php | own schedule exclusion constraint; btree_gist extension | DB::statement | DB::statement | both local DDL, DB effects permitted only in schema execution |

The literal seventh migration requires admission **before Schema::create**, not
inside its Blueprint closure or before a foreign model lookup that does not
exist. The extension statement in 010030 must also be behind admission.
The two own-only migrations require no owner source edits and are outside the
33-path candidate lease. Their four direct bodies remain local: no-DB probes
must reach a labeled Schema/DB effect trap, rather than an invented unavailable
capability. Extension use is real database DDL; local means owner/schema scope,
not zero I/O. Their successful DDL/rollback correctness belongs to isolated A3.

The framework migrate gate is distinct: an accepted root-owned migrate record
and `RuntimeApplication::handleCommand` / `RuntimeConsoleKernel::call` admission
must refuse the academy migration operation before Migrator prepares its
repository/connection, across all nine files. The existing APIs call
`CompositionManifest::requireOperation`; the actual migrate record and
preconnection harness are still held for root decision. Proposed harness cases
are actual `handleCommand` and `Kernel::call('migrate', ...)`, reset application
and fresh process, zero connection/Schema/SQL counts, plus rollback/direct-body
cases. Merely requiring all nine files or calling owner `up()` guards cannot
prove framework preconnection safety. No common source grant is implied.

### AC-D2: audience status branches admit before the first query

`ClubVettingAudienceReaderImpl::recipientIds` and its
`ClubVettingAudienceReader` binding become explicit branch targets in
`AcademyOperations`. Keep the current status/resolution validation first.
For valid pairs, use the following finite branch decision **before**
`ClubStaffVerification::query()->with('clubStaff')->findOrFail(...)`:

| status | resolution_kind | Before initial query |
| --- | --- | --- |
| submitted | null | require academy.vetting.review_authority |
| in_review | null | require academy.vetting.review_authority |
| approved | approved | require academy.vetting.review_authority; school unknown |
| rejected | revoked | require academy.vetting.review_authority |
| prescreen | null | applicant-only local SQL |
| prescreen_hold | null | applicant-only local SQL |
| changes_requested | null | applicant-only local SQL |
| rejected | rejected | applicant-only local SQL |
| withdrawn | withdrawn | applicant-only local SQL |

The approved branch conservatively requires reviewed Identity authority
(identity, B2 scoped authorization pending) even for an eventual external club:
the current signature has no trustworthy pre-query school fact. Do not add an
unverified caller `schoolId`, assume external, query to learn school, or block
all audience branches. After future admission succeeds, retain the existing
school-null test so approved external clubs still return applicant-only IDs.
Keep status as immutable event status, `clubStaff` ownership/school equality,
applicant user ID, and ID deduplication. `reviewerIds(schoolId: ...)` separately
admits at its method entry before tenant/reader execution; audience admission
is additional protection against the earlier own query.

Invalid pairs (including approved/null, rejected/null, withdrawn/revoked,
submitted/approved, unknown/null) still throw the existing LogicException with
zero admission, SQL or collaborator calls. All nine valid pairs need actual
method probes after implementation, through default direct new,
abstract/concrete/alias make, public build and named policy injection. The four
pending pairs must yield the named unavailable envelope with zero initial
query; the five known-local pairs must reach an explicit own DB trap. Pure
validation and local SQL do not require a reviewer object. Default policy
construction must therefore also be lazy. Test approved with no loaded school
fact: a fake external row is not evidence of pre-query safety.

### AC-D3: constructor and method dependency work is finite and explicit

`beforeResolving` remains a finite early guard on **unconditionally pending**
abstract/concrete/alias targets. It must not block constructing branch-local
helpers or the audience binding. It is defense in depth: `Container::build`
bypasses that callback, and direct new has no container admission. Every
pending or branch-pending body must perform its own admission before effects,
and every default constructor chain must remain inert without foreign type
resolution or foreign objects.

Preserve the real parameter type and its existing **parameter name** for named
injection, using `RealType|\\Closure|null $name = null` for each collaborator
listed below. Apply this to all collaborators in those constructors, including
local helpers and currently bound Kernel contracts, so build/default new cannot
enter another constructor before admission. Accept explicit real objects and
lazy closures; never invoke a closure in a constructor. After the relevant
local validation/admission, obtain the actual object from the supplied value or
the existing container and validate against its real declared type. Keep
readonly collaborators immutable; lazy resolution can use local variables or
helpers returning the object rather than assigning a readonly field twice.
No new parameter carrying a mandatory container/manifest dependency is allowed.
The local AcademyAdmission helper may resolve the actual local
CompositionManifest only when admission is needed, invoking its real
`requireCapability($id)`. Missing manifest/selection fails closed; it must not
guess facts or treat absence as available. The finite operation map and root
fragment determine owner/reason. No foreign-provider resolution or fake port
implementation substitutes for an admitted object.

A nullable named type with a default alone is insufficient: current
`Container::resolveClass` and `BoundMethod` call a bound type before returning
its default. The union type is deliberately handled as a default primitive by
actual `Util::getParameterClassName`, without reflecting the foreign class.
`optional-probe.php` tested actual Container make/build and BoundMethod call on
PHP8.5.8 with bound and unbound real ScheduleSource type names. It reproduces
the nullable binding effect, and records zero foreign autoload/binding/closure
effects for union defaults. Named actual Container injection retains identity.
These are parameter-shape prototypes, not corrected production classes.
Actual rewritten classes must repeat the paths in the final isolated projection
with real Kernel bindings and no contextual primitive override for these names.

The next table is the complete 33-path prospective scope. Paths are relative
to `Modules/Clubs/`; current hashes, actual constructor signatures and public
methods are recorded in `prospective-source-audit.json`. Entries marked lazy
require default optional/lazy conversion of **every named collaborator shown**;
this includes all 18 existing constructors in that scope.

| # | Prospective path | Actual constructor names → required work | Method/registration policy |
| --- | --- | --- | --- |
| 1 | `src/ClubsServiceProvider.php` | no own constructor; preserve real inheritance | real provider/registrars; inherited app injection; four role traces |
| 2 | `src/Infrastructure/Composition/AcademyAdmission.php` | new proposed helper; no mandatory constructor chain | proposed local fail-closed manifest admission; no eager ctor |
| 3 | `src/Infrastructure/Composition/AcademyOperations.php` | new proposed helper; no mandatory constructor chain | proposed finite method/branch/target map; no eager ctor |
| 4 | `src/Application/Membership/ClubMembershipWriter.php` | machines, parents, events, registry, tenant, audit → all lazy union defaults | membership.execute; recordParentApproval also parent_relationship |
| 5 | `src/Application/Vetting/ClubVettingProcessHandler.php` | machines, prescreen, files, clubs, teachers, events, registry, tenant → all lazy union defaults | vetting.execute plus files/prescreen/school_sanctions by method |
| 6 | `src/Application/Materialization/MaterializeClubSessionsJob.php` | tenant, settings, schools, calendar, upsert, reconciliation, overlaps, audit, events, registry → all lazy union defaults | sessions.materialize before transaction/query/date |
| 7 | `src/Application/Sessions/CreateAdHocSession.php` | tenant, leadership, overlaps, schools → all lazy union defaults | sessions.ad_hoc before transaction/query/date |
| 8 | `src/Application/Sessions/MarkAttendance.php` | policy, events, registry, tenant → all lazy union defaults | invalid status local; valid sessions.attendance before transaction |
| 9 | `src/Application/Overlap/LessonOverlapCheck.php` | settings, lessons, audit → all lazy union defaults | sessions.lesson_overlap before settings/Journal/audit |
| 10 | `src/Application/Materialization/CalendarFilter.php` | calendar → all lazy union defaults | skips(false) local false; true sessions.calendar before resolution |
| 11 | `src/Policies/ClubAttendancePolicy.php` | tenant, leadership, memberships, schools → all lazy union defaults | pure invalid IDs local; school sessions.attendance before query; external local SQL |
| 12 | `src/Domain/Fsm/Guards/ClubMembershipGuard.php` | settings, parents, minor → all lazy union defaults | invalid request/activate local; valid request local SQL; activate parent/settings before lock |
| 13 | `src/Domain/Fsm/Guards/ClubVettingGuard.php` | teaching, fastTrack → all lazy union defaults | UUID/verdict/generation/heldCase/reason local; valid fastTrack/approval school_sanctions |
| 14 | `src/Domain/Fsm/Policies/ClubMembershipPolicy.php` | leadership, parents, settings → all lazy union defaults | request/applicant pure negatives/self local; parent branch pending; leader local vetted SQL |
| 15 | `src/Domain/Fsm/Policies/ClubVettingPolicy.php` | tenant, container → all lazy union defaults | system pure; creation/applicant local SQL; reviewer/moderator/reviewerIds review_authority |
| 16 | `src/Domain/Predicates/IsMinorStudent.php` | ages → all lazy union defaults | membership.parent_relationship before age resolution/catch |
| 17 | `src/Infrastructure/Files/ClubVerificationAttachable.php` | policy → all lazy union defaults | canPublish local false; canView/canAttach files.verification_visibility before query |
| 18 | `src/Infrastructure/Listeners/SchoolEnrollmentClosedListener.php` | memberships → all lazy union defaults | invalid envelope local; valid events.school_enrollment_closed before close; registration held |
| 19 | `src/Infrastructure/Notifications/RegisterCategories.php` | no own constructor; preserve real inheritance | no ctor; declaration export held; register events.notifications_category pending |
| 20 | `src/Infrastructure/Vetting/ClubVettingAudienceReaderImpl.php` | policy → all lazy union defaults | finite nine-pair audience policy; validation/local branch preserved |
| 21 | `src/Domain/Detectors/MinorWithoutParentApprovalDetector.php` | settings, tenant → all lazy union defaults | detectors.parent_age before now/foreign SQL |
| 22 | `src/Domain/Detectors/SessionOnExcludedDayDetector.php` | settings, tenant → all lazy union defaults | detectors.school_calendar before foreign SQL |
| 23 | `src/Domain/Detectors/OrphanSchoolMembershipDetector.php` | no own constructor; preserve real inheritance | no ctor; detectors.school_enrollment before foreign SQL |
| 24 | `src/Presentation/Console/ExpireClubPrescreenHoldCommand.php` | no own constructor; preserve real inheritance | no own ctor; optional union handle; vetting.expire_holds |
| 25 | `src/Presentation/Console/MaterializeClubSessionsCommand.php` | no own constructor; preserve real inheritance | no own ctor; optional union handle; sessions.materialize |
| 26 | `src/Presentation/Console/RunClubDetectorsCommand.php` | no own constructor; preserve real inheritance | no own ctor; optional union handle; detectors.run |
| 27 | `database/migrations/2026_09_15_010000_create_org_clubs_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 28 | `database/migrations/2026_09_15_010010_create_org_club_staff_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 29 | `database/migrations/2026_09_15_010020_create_org_club_members_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 30 | `database/migrations/2026_09_15_010030_create_org_club_schedules_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 31 | `database/migrations/2026_09_15_010040_create_org_club_sessions_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 32 | `database/migrations/2026_09_15_010050_create_org_club_attendance_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |
| 33 | `database/migrations/2026_09_15_020000_create_org_club_staff_verifications_table.php` | no own required constructor; direct up/down probes | both bodies migrations.cross_owner_fk before first effect |

The provider inherits ServiceProvider's real application constructor: build/new
must receive the actual RuntimeApplication by name (`app:`); a zero-argument
provider is not a valid entrypoint. Commands have no own constructor and retain
the real Command constructor/signature. Seven migrations have no own required
collaborator constructor and retain Migration construction. RegisterCategories
has no constructor and implements the now root-relocated exact interface; its
projected loading still awaits separate common extraction review. No source
deletion or removal of implements may conceal that surface.
The two proposed composition helpers must have no required foreign/default
collaborator chain. OrphanSchoolMembershipDetector has no constructor: admit
`memberIds()` before its first query; do not invent constructor work there.

Each command's handle parameters also use the same optional union shape,
retaining **all actual names**:

| Real command | Existing handle collaborators | Admission before body effects |
| --- | --- | --- |
| ExpireClubPrescreenHoldCommand | tenant, settings, schools, process | academy.vetting.expire_holds before collaborator resolution/Settings/now/query |
| MaterializeClubSessionsCommand | materializer, tenant | academy.sessions.materialize before resolving materializer/tenant or club query |
| RunClubDetectorsCommand | doubleActiveMembership, statusFlagMismatch, minorWithoutParentApproval, wrongVerificationPointer, duplicateSessions, sessionsOnExcludedDays, overlappingSchedules, orphanSchoolMembership, tenant | academy.detectors.run before tenant runPlatform and first of nine finding queries |

Keep the actual Symfony/Laravel command registration and invocation; do not
replace them with UnavailableCommand. Pure input validation may remain before
admission when it needs no collaborator/effect. Supplied named objects do not
grant capability, and lazy closures must remain uncalled when admission fails.

### Meaningful final target matrix and local negatives

The operation ledger must map every public method recorded in the source audit
to its exact family or local/branch disposition, not just each class. Writer
request/requestAction/activate/reject/withdraw/leave/remove/closeByProcess/
transitionAction and recordParentApproval are pending before query/FSM/event;
recordParentApproval also admits parent relationship. Every public vetting
handler method (including twelve audited methods, not just submit/fire) admits
vetting execution plus its actual files/prescreen/teacher suboperation before
effect. materialize/create and valid mark admit before transaction/query/date;
invalid attendance status preserves its pure rejection before admission.
LessonOverlapCheck::check admits before settings/audit even for external
not_applicable (its current path still audits); CalendarFilter::skips(false)
stays local false and skips(true) admits before resolving calendar. Attendance
authorize preserves pure invalid club/school ID rejection; known school ID
requires school facts/authority before its first Club query. External session
stays local platform-timezone/leader logic and reaches a local SQL trap without
loading school/Identity readers. No fake platform tenant or foreign facts are
constructed merely to make a local branch succeed.

Membership guard request invalid payload is local false; a valid payload
reaches local active-club/duplicate SQL trap. activate missing club_id stays
false; otherwise settings/parent/age admission is before lock/query and outside
the existing catch(Throwable), which cannot swallow CapabilityUnavailable.
Membership request policy null actor/invalid student stays local false, then
parent/settings admission precedes any parent lookup or local Club query.
applicant preserves self-actor true and missing-student/null-actor false;
other actors admit parent authority. leader preserves local vetted leadership;
invalid actor/club short circuit is a no-I/O negative, valid local rule reaches
the real local leadership query trap. invokedByMembershipService retains its
backtrace false negative and true writer-only rule. close policy null actor
true/non-null false remains local.

Vetting guards UUID/verdict/reason/generation/held-case checks and policy system
remain local, with valid/invalid pure cases. creation/applicant policy invalid
actor/ownership inputs remain local denial, and valid local inputs reach local
query traps. fastTrack/approval guards, reviewer/moderator policies and
reviewerIds admit sanctions/review authority before their initial staff query
or foreign reader resolution; pure fastTrack invalid user rejection remains
local where it precedes all effects. IsMinorStudent admits before age
resolution and outside conservative catch handling. The two detector
constructors listed in the table become lazy; all three cross-owner detector
methods admit before now/SQL. Five other detector classes retain their six
local query methods. Files canView/canAttach admit before verification query/
policy resolution; canPublish stays local false. Listener malformed envelope
validation stays local; valid handle admits delivery before membership close.
Its actual registered seam remains held for root API integration.

For each pending method and branch, exercise these separate cases in fresh
target processes or explicitly reset state: abstract make (where bound),
concrete make, every actual registered alias (none may be invented just to
increase counts), public Container::build(concrete), direct default new,
container call of method with defaults, and direct method with supplied named
real/local or lazy dependencies. Actual already-admitted collaborators are
permitted for injection; no foreign implementation/stand-in or guessed result
is permitted. Callable traps prove closures were not invoked; where real
objects are available, identity/named injection must also be checked. Record
unavailable operation/owner/reason and zero DB/Schema/transaction/date/network/
dispatch/foreign constructor/autoload attempts. Direct build of an abstract
interface is not constructibility: retain its normal not-instantiable denial,
then test build of the actual bound concrete. A factory failure before a
constructor is insufficient. Branch-local helpers must construct on make,
build and default new and run the local negative without global admission.

`callback-case-ledger.json` retains **all 63 distinct subject/edge/role IDs** and
all three factory IDs from the immutable topology receipt. Final tests obtain
the real stored closures from StateMachineRegistrar and invoke each separately,
then each actual registerCreation factory, with guard/policy/action outcomes
matching the preserved branch rules above. Reused reviewer/system/applicant
closures are still checked for every stored edge. Count local pure, local SQL
trap, branch-pending and pending cases separately; there is no honest single
local/pending callback aggregate. Preserve from/to, active/vetted rules,
generation/held-case matching, non-self-review, school equality, incomplete
prescreen denial, finally cleanup and exact retention text.

Four actual provider role boots must capture the original seven bindings:
scoped ClubVettingProcess→ClubVettingProcessHandler,
ClubLeadership→ClubLeadershipReader,
ClubMembershipReader→ClubMembershipEloquentReader,
ClubVettingAudienceReader→ClubVettingAudienceReaderImpl,
ClubScheduleWriter→OpenScheduleRow,
ClubAttendanceWriter→MarkAttendance; bind
ClubMembershipService→ClubMembershipWriter. All seven remain in all four roles.
Commands are the three real classes in console/scheduler, absent http/worker;
expiry everyMinute/withoutOverlapping is scheduler-only; migration directory
console-only. Both FSM subjects/three factories, attachment, two retention
contours/seven models, and local supplied-connection write guard remain active
in the declared roles. Runtime record totals must come from compiler/trace.
No new routes, queue job, Commerce call, Social provider or schedule is implied.

### Root dependencies remain visibly held

Current real registration APIs are StateMachineRegistrar::register /
registerCreation, AttachmentRegistrar::register and
LifecycleRegistrar::registerErasure, plus CompositionManifest::requireCapability.
Use those exact APIs. Source audit finds **no LocalEventConsumerRegistrar** in
Kernel/runtime, and EventRegistry supplies no accepted local registration API.
Hold schema/consumer registration until root supplies an independently reviewed
actual API and exact lease; JSON handler naming cannot close the surface.
The actual root migrate record/preconnection harness also remains held.

During correction root confirmed independent Notifications common-export-decision
PASS and implemented the pure exact six-declaration closure
CategoryRegistrar/CategoryRegistry/CategoryDefinition/CategoryKey/
NotificationCategory/NotificationChannel under
`packages/contracts/notifications/src/`, preserving exact bytes/FQNs and one
physical source. Root separately moved School TransferNotifier to
`packages/contracts/school/src/`; none of these seven moves is an Academy edit
or Academy source grant. Common extraction awaits separate implementation
review; the correction audit validates the six destination hashes against the
historical original captures. No executable Notifications registry/provider is
exported; wire readiness remains pending. Kernel49/contracts23 (root-reported
new count) and the five Files declarations require no repeated extraction.
Revised source SL-D1/SL-D2 acceptance,
schema/event dependencies and final source closure remain unresolved. Owner
code acceptance, when achieved, cannot be called whole A2 acceptance.

### Correction evidence and re-review handoff

Final successful commands in this correction (all final exits 0):

```text
pwd && git status --short && git rev-parse --show-toplevel
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/academy-detail-correction/source-audit.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/academy-detail-correction/run-target.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/academy-detail-correction/amend-detail.py
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/academy-detail-correction/check-correction.py
```

Target runner invoked existing `scripts/hybrid/artifacts.py::target_php` with
only optional-probe.php and own ignored scratch; helper verified readonly
checkout/network none and cleaned its own bounded tooling project. Receipt:
PHP8.5.8, 12 parameter-shape cases, zero foreign objects/DB/closure effects,
exit0. Source audit checks 115 reviewed inputs (109 unchanged physical paths
and six byte-identical root relocations), all 33
prospective paths, nine migrations/18 bodies (14 pending/4 local), nine valid
audience pairs, 63 immutable topology IDs and three factories. It is lexical
source evidence, not AST/site completeness or execution acceptance. Previous
review and author input hashes are frozen in preserved-input-hashes.json.
Artifact/detail hashes and final bounded consistency checks are in
correction-checks.json. No production files, status, prior receipts/captures,
DB, .env, global Docker state, commit or push were changed by this author.
An intermediate audit rerun exited1 when concurrent root extraction removed
the six historical physical paths; the rerun now validates exact destination
bytes and records the expected relocations. Two intermediate correction-tool
checks also exited1 (non-idempotent amendment lookup and an inappropriate global
clean-production assertion during root work). These were corrected to an
idempotent detail rewrite and own Clubs-scope checks; final reruns exit0.
The root's seven expected contract moves and common manifest/Composer edits
are external changes, preserved and recorded separately from this author's
zero production edits.

**Ready for a separate independent material re-review**, especially the default
union parameter policy under real bindings, approved unknown-school audience
branch, seven pending migration units vs four local bodies, exact 33-path scope,
all63 callbacks/three factories, and held root APIs. No implementation grant
or source acceptance is requested from this correction's own PASS receipts.
