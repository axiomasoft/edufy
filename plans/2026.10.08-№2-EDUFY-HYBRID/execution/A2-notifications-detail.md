# A2 Notifications — owner detail for independent review

2026-10-09. **ND-D1 corrected detail ready for separate independent recheck;
no production implementation grant.** Current correction lease is this document,
`artifacts/A2/notifications-detail-correction/**`, and ignored scratch
`storage/hybrid/notifications-detail-correction/**`. Prior detail/review snapshots
and RED/framework prototypes remain unchanged. Future source lease, only after
independent material recheck and root grant: the exact25 existing owner paths,
two new owner paths and one fragment in notifications-detail-correction/
implementation-envelope.json; no whole-directory source lease is implied. Common exports, Composer,
Kernel, bootstrap and aggregate manifests belong to root. No source edits,
commit/push, `.env`, DB, other project, skills, or global Docker operations.
Cwd/Git root both verified `/home/vostrikov/projects/edufy`; unrelated changes
preserved. A1 accepted, A2 incomplete; B5 delivery acceptance remains pending.

Authority: ACTIVE/status/handoff, fourth checkpoint and fifth-batch map,
Notifications prompt, A2 batches §§5/7, bootstrap five source-closure criteria,
R1 and B5. Notifications owns categories/preferences/intents/delivery rules;
producer domains own audience/visibility, Identity owns contacts/canonical
recipient facts, Platform owns remote settings/lifecycle, Files owns files.
No foreign provider, foreign ORM, or copied producer rules may enter this tree.

## Current source facts

`notifications-detail-correction/source-inventory.json` records **45 current
Notifications PHP files**:36 src,8 database (six migrations/two factories),one
event-routing resource. Historical `capture.py` recorded 51 before six exact
declarations moved; that snapshot is retained. It preserves exact byte
hashes and lexical imports/method names plus owner-scoped **55 A1 registration
candidates,250 code links,103 data links** with original IDs/source hashes.
These are planning candidates, not complete AST coverage or runtime receipts.
Root tests are not part of that module inventory; explicit test exclusion and
all framework/package/Kernel/contract PHP must appear in final-tree inventory.
The current fragment describes only provider/migrations plus generic
`notifications.business`; it does not yet represent actual registrations.

Actual provider `register()` has seven sites, preserving their lifetimes:
CategoryRegistry -> DatabaseCategoryRegistry (bind); TrustedNotificationProducer
(scoped); NotificationProducer -> that scoped producer (bind/lazy closure);
Contingent TransferNotifier -> local Infrastructure TransferNotifier (bind);
EventRoutingRegistry (singleton/resource factory); PreferenceResolver ->
ResolvePreferences (bind); NotificationBus -> Notify (bind/lazy factory).
The bus factory builds four local channel drivers and eagerly resolves
preferences/allowlist/tenant/audit/Journal visibility/Identity accounts/settings
when **the bus is resolved**, not at provider registration. Keep that distinction.

`boot()` currently resolves foreign DataLifecycleRegistry twice: one retention
descriptor Notification -> NotificationRetentionPolicy and erasure contour
`notifications` with Notification/NotificationPreference/NotificationDeliveryIntent
and exact basis `DP-08 §2.3: каркас учётной записи и доказательства явной заявки на удаление.`
It registers two real commands; schedules both every minute, withoutOverlapping;
and loads migration directory. Conditional routes.php is absent. There are no
HTTP controllers/routes, FSM subjects, attachment registrations, Gate policies,
morph map, broadcasts or ConnectionEstablished listeners in this provider.
No Files import/resolver exists in current Notifications source; keep Files
readiness pending without inventing an executable Files entrypoint.

`DigestJob` is a readonly service with `run(DateTimeImmutable)`, not ShouldQueue,
Dispatchable or a serialized queue carrier. No notification queue job exists.
The schedules invoke commands, not jobs. No root console registrations remain.
Do not manufacture worker jobs/retry/failed hooks merely to populate a matrix.

`events-registry.json` has no producer schemas and one consumer handler name,
`notify.route_event` -> RouteDomainEventListener. The owning provider currently
does not install that JSON entry into Laravel dispatcher. Its routing resource
contains **42 event names**. One route has audience `club`, which the current
ResolveRecipients match does not support; do not silently implement club
audience or report all routes operational. Preserve current validation and
record this existing B5 audience gap. Declarative routes are configuration,
not provider invocation or successful transport subscription.

## Implementation proposed after independent review/root grant

1. Invoke the real NotificationsServiceProvider in four roles. Replace only
   descriptor-time DataLifecycleRegistry resolution with existing
   Edufy\Kernel\Lifecycle\LifecycleRegistrar. Preserve model/policy/handler,
   three erasure models and basis text. Use RuntimeSelection: schedules only
   scheduler; both actual commands console+scheduler; migration paths console
   only. Keep seven binding scopes. The EventRoutingRegistry resource factory
   remains local, validated and singleton. HTTP/worker have no commands,
   schedules or migrator directory. Trace determines actual record totals;
   55 A1 candidates are not 55 provider registrations.

2. Add local Composition/NotificationsAdmission and finite
   NotificationsOperations using existing CompositionManifest::requireCapability.
   Global beforeResolving must precede Laravel typed callback is_subclass_of.
   Map both abstract and concrete dangerous defaults, plus exact foreign
   collaborator targets. Preserve explicit named injection while making
   pending concrete constructors lazy/defaultable. A global resolver guard
   alone is insufficient: Laravel Container::build bypasses its
   beforeResolving hook. Build/new/method paths therefore also need local
   lazy dependencies and first method admission before resolution/effects.
   The exact constructor/resolver candidates remain in foreign-inputs.json;
   Kernel tenant/audit/DTO declarations are distinguished from foreign
   execution, and syntax markers never become a namespace allowlist.

3. Keep Notify's five public operations. notify/notifyRecipients/
   deferParentNotification admit delivery **before** authorize (which queries
   registry), tenant assertion, recipient canonicalization, now/date work,
   preference query or row creation. enqueueDigest admits durable digest
   execution before tenant assertion/firstOrCreate; sweepDigestIntents admits
   relay before DataLifecycleRegistry/UUID/transaction/claim mutation.
   Preserve category emitter check as the first business authorization after
   admission, school scope, canonical recipient check, preferences, channel
   floor, durable full partition keys, stable dedup/claim-token checks,
   sensitive visibility recheck, network outside transactions, bounded retry,
   dead/abandoned/digested states and afterCommit behavior. Do not return fake
   NotificationData, zero delivered count or successful unavailable send.
   NotificationBus factory admits its named delivery operation before driver
   construction or make of any collaborator. Concrete Notify default make,
   build and direct new cannot bypass operation admission. Transfer adapter
   admits before make(NotificationBus), including direct injected-container
   path. No direct Contingent executable source may be loaded for its port.

4. DigestJob::run admits digest preparation before LifecycleSchoolDirectory
   or tenant context traversal; command bodies admit before resolving their
   optional DigestJob/NotificationBus args and before now()/option/log/info.
   Preserve actual signatures/options and genuine command class registration;
   unavailable uses normal nonzero command envelope, never substituted
   UnavailableCommand. Relay command --limit=100 remains bounded in Notify.
   Private DigestJob catch(Throwable) and Notify relay catch(Throwable) must
   explicitly rethrow CapabilityUnavailable before logging/retrying/mutating
   if an unavailable collaborator escapes inside them. Initial admission
   normally makes these branches unreachable while pending; alternate-path
   review must still prevent a future mid-operation unavailable from becoming
   success or a retry database effect. Original unknown external send outcome
   reconciliation remains B5; do not change its semantics in this lane.

5. Preserve local DatabaseCategoryRegistry definition/assertEmitter queries,
   ResolvePreferences/CrisisFloorBreachDetector queries, CategoryCast,
   NotificationPreference default-enabled creating callback, channels,
   DigestWindow and DeterministicJitter. These local SQL operations are active
   behavior, not pure no-I/O successes; no-DB probe reaches a trap where a
   real local query is expected. Make ModuleIdentity's ModuleCatalog dependency
   lazy so DatabaseCategoryRegistry can construct without Platform executable
   source. register(CategoryDefinition) admits producer/catalog synchronization
   before caller() and its first write; caller()/shortFor() admit module
   provenance lookup before catalog traversal/class_exists/reflection.
   Preserve deriving owner from trusted loaded source, never request data.
   Do not install producer helpers into Notifications or bypass their owner.

6. RegisterModuleCategories default construction and register() admit catalog
   synchronization before ModuleCatalog::modules, dynamic is_subclass_of,
   app($class), or registrar invocation. Its finite current 11 candidates,
   category keys, source hashes and owner profiles are producer-registrars.json.
   Exporting CategoryRegistrar does not authorize loading those implementations.
   Keep dynamic witness/A1 IDs and pending operation instead of deleting the
   helper. TrustedNotificationProducer remains scoped, query-free/lazy to
   construct; module() with an already-attested eventOwner remains local,
   otherwise ModuleIdentity handles pending provenance. forEvent keeps exact
   RouteDomainEventListener caller denial first, then admits event attestation
   before EventRegistry::definition/callback. Preserve previous eventOwner
   restoration in finally and nested-scope behavior. No global EventRegistry
   scan or fake event owner may establish emission authority.

7. ResolveRecipients::resolve admits producer audience resolution at entry
   before any Identity/Journal/Clubs call; final AccountReader canonicalization
   is pending even for scalar user/billing/user_if_present branches.
   potentialParentIds keeps its genuine local [] early branch for user,
   user_if_present,club_vetting,crisis,billing,school_admin,enrollment_decision;
   the student/lesson/assignment branch admits before parent/audience calls.
   Preserve payload validation, unique recipient list, conditional deadline,
   canceled enrollment decision branch, required billing initiated_by error,
   crisis mandatory roles and unsupported audience failure. Crisis resolution
   has no AI dependency: settings/Identity unavailable must not yield empty
   recipients or bypass compulsory recipients.

   RouteDomainEventListener lazy default construction and handle admit event
   delivery before producer attestation, routing or recipient/send work;
   direct supplied local dependencies cannot skip the check. Retain original
   visibility deferral logic, full event identity, no duplicate parent send,
   parentVisibilityDueAt and promotion deadline propagation for future B5.
   Register the exact local consumer descriptor only through an existing
   reviewed owner event-registry API. No such local API has been identified
   in this inspection; root must supply/decide it before claiming a registered
   event entrypoint. JSON plus direct handle alone is insufficient.

8. RecipientSettings resolve/integer admit recipient settings before tenant
   school lookup/membership or settings resolution; retain historical
   recipient platform-default fallback and context restoration. ResolveCrisisRecipients
   admits settings before reading role list; preserve nonempty list validation.
   ChannelAllowlist retains local category allowed-channel false and crisis
   InApp true branches; only remaining settings branch admits before
   SettingsPort. Its constructor must be lazy, so those local branches do
   not require Platform source. PreferenceResolver remains local and active,
   including crisis InApp fallback. UnconfiguredChannelDriver channel() stays
   local; external deliver admits an exact push/email/sms unavailable capability
   before any driver effect, while InApp deliver returns stable deliveryKey.
   No production fake external ack is permitted.

9. NotificationRetentionPolicy must construct with lazy partition/retention
   collaborators so its metadata methods (model/mechanism/settingKey/guards)
   remain active without Platform source. purge admits partition lifecycle
   before new model/getTable/partition call/settings/group traversal. Preserve
   detach-drop, ntf.retention_days, crisis years floor, platform bound for
   empty partitions, newest row bound and per-school context. ErasureHandler
   default construction must be lazy; erase admits lifecycle traversal before
   its **initial preference delete**, then preserves anonymization, abandonment,
   full (created_at,id) pagination, bounded batches and deadline retry semantics.
   Registration does not prove purge/erase execution. No generic fake lifecycle
   facade belongs here. DigestFlagWriterDetector::violatingFiles admits source
   audit before shell_exec: currently it shells out and scans global Modules,
   so it cannot be called as a harmless local detector in a closed tree.

10. Preserve six migrations as A3 inputs, without DDL execution. Two create
    migrations load School/User for foreign FKs; harden intents traverses
    DataLifecycleRegistry; categories migration executes global producer
    scanner **after** initial DDL. Admit all shipped migration up/down bodies
    before model/Schema/DDL/foreign lookup while schema reconstruction is
    pending, with specific subreason IDs retaining A1 data links. No FK
    redesign is silently performed here. Root's framework migrate entrypoint
    must also reject before opening a connection; owner up() guards alone
    cannot prove zero framework DB effects. Preserve category floor CHECK,
    both floor trigger functions/triggers, owner immutability check in registry,
    preferences FK and rollback history protections for A3/B5 review. This
    category registration surface participates in BF-02 guard attribution;
    do not erase it or exempt whole Notifications namespace to make a guard
    green. Factories using foreign User/School are either explicitly excluded
    by production-tree inventory or receive pending definition admission;
    test-only use stays separately recorded, not a foreign-FQN allowlist.

## Exact pending capabilities

Separate entries carry owner/reason and actual method/record/case mappings.
Generic notifications.business may remain readiness metadata, proving no seam.

| Capability family | Owner/reason | Actual surface |
| --- | --- | --- |
| notifications.delivery.send / transfer / parent | notifications, B5 owner intent/contact/visibility integration | Notify notify/notifyRecipients/deferParentNotification, bus factory, transfer adapter |
| notifications.digest.prepare / enqueue / relay | notifications, B5 durable reconciliation with B2/B4 facts pending | two real commands, DigestJob::run, Notify enqueueDigest/sweepDigestIntents |
| notifications.recipients.identity | identity, B2 contacts/canonical recipient/parent/crisis facts | AccountReader, ParentRelationshipReader, CrisisStakeholderReader sites |
| notifications.recipients.school_audience / visibility / school_membership | school, B5 audience and sensitive authorization pending | Journal audience/ParentVisibility, SchoolMembershipReader |
| notifications.recipients.academy_audience | academy, B5 producer audience pending | Clubs ClubVettingAudienceReader |
| notifications.settings.recipient / crisis / channel | platform, B4 settings protocol pending | RecipientSettings/ResolveCrisisRecipients/ChannelAllowlist settings branch |
| notifications.categories.synchronize | notifications, B5 producer catalog protocol pending | RegisterModuleCategories, DatabaseCategoryRegistry::register |
| notifications.categories.producer_identity | platform, B4 catalog provenance protocol pending | ModuleIdentity lookup |
| notifications.events.attest | platform, B1 event registry protocol pending | TrustedNotificationProducer::forEvent |
| notifications.events.route | notifications, B5 consumer delivery protocol pending | RouteDomainEventListener::handle |
| notifications.lifecycle.purge / erase | platform, B4 partition/context lifecycle pending | NotificationRetentionPolicy::purge, NotificationErasureHandler::erase |
| notifications.channels.push / email / sms | notifications, B5 real channel provider absent | actual UnconfiguredChannelDriver::deliver per channel |
| notifications.detectors.source_audit | notifications, closed source audit needs admitted artifact inventory | DigestFlagWriterDetector::violatingFiles |
| notifications.migrations.execute | notifications, A3 schema/role rebuild pending, FK/catalog/lifecycle subreasons | six shipped migration up/down bodies plus root migrate entrypoint |
| notifications.files | files, B3 public file protocol pending | readiness only; no current executable Files seam |

The executable planning map in operation-plan.json fixes one owner/reason
per capability and enumerates proposed default-container admissions. It is
not an actual invocation receipt. No fictitious shared ORM adapter fulfills
any entry. Default collaborator maps distinguish published
SchoolMembershipReader (school owner although Identity FQN) from Identity ports.

## Accepted exact common declarations — root integration retained

`common-dependency-request.json` records source/destination/type/SHA, source
consumer sites/hashes and dependency closure for six Notifications declarations:
CategoryRegistrar -> CategoryRegistry; CategoryRegistry -> CategoryDefinition,
CategoryKey,NotificationCategory; CategoryDefinition -> CategoryKey,
NotificationChannel. Remaining references are PHP scalars/builtins only.
Destination `packages/contracts/notifications/src/<name>.php`; keep original
FQNs, all bytes (including validation), one physical source, classmap and exact
manifest exports, owner notifications, **wire_ready=false**. No broad namespace
or Contracts folder export. Interfaces declare local PHP registration calls,
not a network contract. Two values enforce pure key syntax/channel/crisis-floor
invariants; their constructors are executable pure validation, not empty DTOs.
Do not strip that validation to reclassify them as data. They hold no ORM,
callbacks, service locator, handler names, I/O or business collaborator.
Independent review must explicitly assess this exact compatibility exception.

Consumers span Notifications plus Government/Academy/School/AiCore/Commerce/
Community/Moderation/Public category helpers (11 actual helper classes).
NotificationCategory's direct qualified imports are Notifications/tests, but
it is part of CategoryRegistry's exact signature closure for every consumer.
Transitive consumers must be added to metadata; lexical direct consumers alone
would understate compatibility. Root already moved the exact seven declarations after separate peer review;
see fifth-batch/exact-common-extraction.json and the independent common-extraction
receipt. contracts23/Kernel49 are current, all seven wire_ready=false.
No DatabaseCategoryRegistry/ModuleIdentity/producer helper/provider extraction.

The second accepted exact move is scalar-only Contingent\Contracts\TransferNotifier,
SHA `b9e14116acc111332079965976316c382b1748908ca460286446e1fac8f4e59a`,
from Modules/Contingent/src/Contracts/TransferNotifier.php to
packages/contracts/school/src/TransferNotifier.php, unchanged bytes/FQN,
owner school, consumers school+notifications, empty dependencies,
wire_ready=false. Actual two local implementations require this interface
at declaration load. Contingent TransferProcessHandler and provider binding
also consume it. This was a distinct root/School owner review request,
not authorization to alter Contingent or load it in Notifications.

No ModuleCatalog/DataLifecycleRegistry/PartitionRetentionPort export is needed
for lazy inert syntax; guard before lookup/effects instead. Already exported
SettingsPort/RetentionDays/LifecycleSchoolDirectory/SchoolMembershipReader and
Kernel49 must not be extracted again. Common consumer registry API, framework
migrate admission and accepted source startup/harness remain named integration
dependencies; this owner cannot close them by raw AST PASS.

## Verification contract and checks actually run

Use fresh closed Notifications Composer projection after accepted detail and
implementation, current lock, exact packages/classmap, foreign Modules physically
absent. Existing signatures are artifacts.py::invoke_projection(mode,input_path,
output,composer,php) with php='target', and target_php(command,writable_root,
extra_env=None); no guessed target script or host autoload substitute.
Four fresh target processes http/worker/scheduler/console must trace real
register/boot, seven binding scopes/factories/origin, commands and actual
command loader, schedule expression/mutex/arguments, lifecycle snapshot,
migrator paths, local resource load, declared classes/included files and
foreign autoload attempts. Query-bearing local services stay unresolved or
trap legitimately; no DB/network/fake rows are used for boot composition.

Exercise real registered commands and scheduled command invocation; bus and
transfer abstract/concrete/alias/contextual make/default build/direct new and
all five Notify public methods; DigestJob::run; actual event consumer once
the registry API exists and direct listener; category scanner/catalog and
producer attestation; settings branches; lifecycle metadata versus execution;
three external drivers versus InApp; source-audit shell path; migration bodies
plus framework migrate. Include nested exception/callback cleanup and
catch(Throwable) alternatives. No current queue carrier exists; if introduced,
worker exhaustion/sync/unserialize/failed tests become mandatory.

Per case prove exact named unavailable before foreign class resolution;
foreign constructors/callbacks/serialization/unserialization/failed/DB/network/
dispatch/shell effects all zero. Included contracts are distinguished from
foreign executable source in filesystem/findFile/class_exists probes. Missing
case/source/site/A1 disposition/proof, stale provider/resource/helper/driver,
wrong capability envelope, effect>0, foreign declaration injection and off-role
schedule/command/migration mutations must reject. Scanner version/hash and
every projected PHP/site with byte spans/classification remain full closure
requirements, including zero-site files. Subject fingerprint hashes source/
classmap/package/process before proof; final receipt hashes proof separately.
Root owns cold/cached comparison,15 trees/56 pairs/112 boots and final acceptance.

Historical original author checks (not repeated by correction):
cwd/Git root/read-only targeted inspections; capture.py
initial run exit1 (profiles are a list), corrected rerun exit0; standalone
run-probe.py target exit0, PHP8.5.8 CLI/image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
The probe loaded original six declarations/11 helper declarations plus reverse
port, executed **zero helpers/providers**, validated seven original invalid
constructor cases,12 categories/four channels, and saw zero unexpected
autoload dependencies. It uses RO checkout/network none/helper-scoped cleanup.
This is original-source declaration compatibility evidence only: not isolated
owner boot, export implementation, event delivery or complete source closure.
Read-only guessed nonexistent paths (contracts composer, old registrar paths,
ledger registration path, CompositionCompiler) returned errors and were
corrected with rg; they are not successful checks. No projection/provider
probe/role matrix/application tests/DB checks have run in this detail lane.

Historical initial independent review request (Common decision now accepted):
challenge exact six export purity/closure/all consumers and separate
TransferNotifier declaration gap; lifecycle and
command role preservation; earliest effect for direct build/new/injected
methods and real commands; producer scanning/attestation and category guard;
local versus pending branch behavior; broad catches; real event subscriber
and framework migration integration dependencies. Source remains held until
that review and root's exact grant.


## ND-D1 exact correction and independent recheck envelope

The review's 14-case counterexample remains unchanged. `?RealType $arg = null`
is not the correction: Container/BoundMethod may resolve it before the body
when bound/contextual. All **47 actual arguments** across **14 constructors
and two command handles** are now listed with old type/name/default, exact
real FQN, new union/default, argument order, admission and first invocation in
[parameter-table.md](../artifacts/A2/notifications-detail-correction/parameter-table.md)
and [parameter-map.json](../artifacts/A2/notifications-detail-correction/parameter-map.json).
Use `RealType|false|null $sameName = null` for each collaborator, including
previous nullable collaborators; use `array $drivers = []` for Notify. Original
named real collaborator injection and supplied driver maps retain identity.
The real type is retained; `false` and `null` only represent lazy defaults.
There are no new interfaces or renamed collaborator arguments.

Constructors remain inert. After the exact method/branch admission, use the
supplied collaborator if present, otherwise resolve its exact real type through
the existing container, in the original business order. Keep readonly properties
unchanged; use local resolved variables or local accessors. Do not resolve every
argument eagerly at method entry. In particular, allowlist false/crisis-InApp,
seven potentialParentIds empty branches, retention metadata, and already
attested producer.module need no pending foreign collaborator. Non-attested
module() must reach ModuleIdentity admission before catalog lookup. Caller denial
in forEvent stays ahead of event admission; nested eventOwner restoration stays
in finally. NotificationProducer is optional in the old source but still eager
if bound as a NamedType; its new union follows the same rule.

The finite maps are joined by stable local audit record IDs:

- [capability-map.json](../artifacts/A2/notifications-detail-correction/capability-map.json):
  all30 exact unavailable capability/owner/reason envelopes, with executable
  case/default/method/surface joins. notifications.files is metadata only.
- [default-map.json](../artifacts/A2/notifications-detail-correction/default-map.json):
  all22 exact abstract/concrete/foreign defaults, with exact/alias/contextual
  make cases, parameter joins and local operation/admission IDs.
- [method-map.json](../artifacts/A2/notifications-detail-correction/method-map.json):
  all24 public seams with current source SHA/line/range, exact first effect,
  concrete named valid input fixtures, method capability, A1 IDs and case IDs.
- [case-map.json](../artifacts/A2/notifications-detail-correction/case-map.json):
  186 finite required cases for direct new, build bound/contextual, supplied
  collaborators, BoundMethod named inputs, default targets and both genuine
  registered/scheduled commands. Each has an exact named unavailable envelope
  and an earliest-effect trap. These are required future owner tests, not
  claimed execution receipts.
- [surface-map.json](../artifacts/A2/notifications-detail-correction/surface-map.json):
  12 actual migration bodies, three external drivers, two exact production
  factory exclusions, and one separately HELD framework migrate case.
- [branch-map.json](../artifacts/A2/notifications-detail-correction/branch-map.json):
  48 local/alternate scenarios, including all11 concrete producer helpers,
  catches, initial erasure delete, metadata/InApp and real local query traps.
- [preservation-map.json](../artifacts/A2/notifications-detail-correction/preservation-map.json):
  117 additional named validation, recipient/context, routing, preference/cast,
  digest, durable delivery, retry/visibility, retention and erasure scenarios.
  Query-bearing success requires future isolated PostgreSQL acceptance; this
  no-DB detail never substitutes successful ORM rows.

`nd.operation.*`/`nd.admission.*`/ND record IDs are explicit **local audit joins**,
not invented composition record kinds or framework registrations. Actual
fragment registration IDs must correspond only to the real seven bindings,
provider, commands, schedules, lifecycle declarations, migration path and local
resource sites under the existing schema/A1 attribution. No held event-consumer
record is reported installed. HTTP and queued-job surfaces are explicitly absent;
DigestJob::run is a direct local service call. Event direct-handle cases do not
prove delivery through the dispatcher. The unsupported club audience stays B5.

Default resolution has a global exact string-key gate before Laravel's typed
beforeResolving is_subclass_of loop. Normalize aliases using the actual container
alias map; no namespace scan/class_exists/Reflection membership check. build/new
bypass that hook, so lazy unions plus first method checks are required. Bus factory
checks delivery.send before constructing drivers or resolving collaborators;
transfer default checks delivery.transfer and its body checks again before the
injected container's bus make. The finite default map also gives SettingsPort
its general settings.resolve gate, while recipient/crisis/channel method seams
retain their more specific capabilities. Do not blanket-guard local CategoryRegistry
or PreferenceResolver: their SQL/query semantics remain active.

Scanner admission precedes ModuleCatalog::modules and RegisterModuleCategories
line19 is_subclass_of for all11 actual helpers; exact current helper byte hashes
and historical A1 attribution are retained in branch-map. Erasure admission is
outside catches/callbacks before line21 initial preference delete. Both broad
catch alternatives rethrow the same CapabilityUnavailable before retry/update/log/
continued success. Owner up/down guards deny before models/FKs/Schema/DDL; framework
connection creation is a distinct held root requirement. Keep migrations' CHECKs,
two trigger functions/triggers and rollback history guards; do not redesign FKs
or make foreign model factories a namespace exemption.

The task ran the existing target_php helper read-only. Its effective Compose
configuration was checked before every probe: pinned PHP image, only tooling
service, network none, root filesystem read-only, no DB/ports, bounded task/helper
invocation bind mounts, /tmp tmpfs. Owned compose down exited0. The final exact
real-type prototypes passed **118 cases, PHP8.5.8, exit0**: 48 unbound/bound/contextual
build/BoundMethod defaults, four named real injection cases, and 66 exact/alias/
actual contextual default-gate cases using the existing CompositionManifest and
CapabilityUnavailable envelope. Collaborator factory effects and foreign
collaborator autoload attempts were0. Laravel support class loads are recorded
separately. Prototypes retain real type names and original argument order; fixture
properties are public for observation and do not claim rewritten owner bodies.
No owner provider, application boot, product SQL, network or shell scanner ran.

Final argv, per-subprocess exits, effective mounts, helper/runner SHA256 and
all118 results are in
[target-receipt.json](../artifacts/A2/notifications-detail-correction/target-receipt.json).
The original14 negative cases were read, not rerun. Correction attempt1 rejected
its overly broad autoload counter (exit255); attempt2 had invalid regex warnings
and is unaccepted despite exit0; attempt3 counted first-load CapabilityUnavailable
as an effect (exit255). Their source/output/receipts are preserved as attempt-1/2/3
artifacts. The final counter distinguishes framework loads by exact namespace,
preloads the legitimate App exception and has no stderr/warnings. A subsequent
material change made the default contextual case a real typed-host build before
its contextual factory; final118 receipt is that stronger case set.

[implementation-envelope.json](../artifacts/A2/notifications-detail-correction/implementation-envelope.json)
contains exact prospective existing/new owner paths and initial hashes, local
helper signatures, role rules and named held dependencies. A fresh independent
reviewer must re-read actual source/argument tables and challenge this finite map,
including current45 source, accepted contracts23/Kernel49, drivers=[], named injection,
first scan/erasure effects, catches and preserved local branches. Root may issue
an exact source lease only after that separate material recheck. Common consumer/event
loader, framework migrate preconnection and accepted native process/source harness
remain root dependencies; no unreviewed common API or source-ready flag is fabricated.
A2/all15 whole-source gates and B5 remain pending.
