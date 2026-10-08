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
