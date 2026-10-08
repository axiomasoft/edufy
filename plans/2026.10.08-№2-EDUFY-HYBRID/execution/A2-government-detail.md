# A2 Government — detail before independent review

2026-10-09, amended after independent Government detail MAJOR. Status:
**amended detail ready for independent recheck; implementation held**. Scope is actual
Government provider invocation, its four process compositions and named owner
entrypoints. This is not acceptance of the Government full source gate or C2.
Authority: current third-batch checkpoint/status, Freeze 1, R1/R3/G1,
`A2-batches-draft.md` §§5/7 and the five source-closure criteria in
`A2-bootstrap-review.md`. Provider and current fragment were inspected as code,
not inferred from plan promises.

Only `Modules/Government/**` and `architecture/composition/government.json`
may change after review. This detail and evidence are the only changes now.
Kernel/runtime/bootstrap/shared manifests/Composer remain integrator-owned.
No commit, DB, network, other project or global Docker operation was used.

## Current evidence and bounded result

`artifacts/A2/government/detail-source-inventory.json` records all **78 current
Government PHP files**, byte hashes, lexical imports and constructor presence.
This is planning evidence, explicitly not AST/site disposition acceptance.
`detail-a1-candidates.json` retains all **85 Government A1 candidates**, exact
IDs, locations and original expressions; it is not a runtime allowlist.
`detail-declaration-dependencies.json` records exact declaration bytes/hashes
for the narrow dependency decisions below. Capture script is reproducible and
does not execute/autoload PHP. Source inventory and A1 include migration,
factory, seeder, lifecycle, event, helper and zero-reference files; source-gate
inventory must later include the complete projected package/Kernel/contracts
tree, not only these 78 owner files.

The fragment currently contains only provider/migrations and two AzGuard
packages/providers. It has no binding/FSM/settings/attachment/lifecycle/morph/
schedule records and declares only unavailable `government.business`.
The provider actually declares 16 bindings/scopes, one AzGuard source tag,
two FSM subjects plus a creation factory, attachment visibility, an expiry
schedule, three morph entries, country/region settings callbacks, region
parents, a connection listener, and four lifecycle registrations. Treat every
existing declaration explicitly; do not silently erase it to make boot green.

There is no `Modules/Government/routes.php`, no Government HTTP controller or
command implementation, and no Government schedule in root `routes/console.php`.
`BuildAnnualContingentSnapshotJob::handle(string)` and
`RebuildMinistryStatsDailyJob::run(...)` are ordinary service methods, not
durable Laravel jobs. The existing expiry job does implement `ShouldQueue`.
HTTP owner probe therefore boots the actual provider and existing framework
health/auth surface; it must report zero Government product routes. No invented
route/command can stand in for container/FSM/settings/event/queue admissions.

## Concrete implementation tasks after review

1. **Owner boot and role selection.** Keep `GovernmentServiceProvider` as the
   invoked owner. Select console migrations with `RuntimeSelection::isProcess`
   and scheduler-only expiry task; HTTP/worker must have neither. Remove eager
   `DB::connection()` at boot. Attach SQL guard to the supplied connection in
   `ConnectionEstablished`, and only inspect manager `getConnections()` if
   existing connections need attachment; never create one. Make attachment
   idempotent per connection. The callback resolves only the local
   `SchoolJurisdictionWriteGuard`, preserving its current denial semantics.
   G1's removal of the old denorm-write path is a C2 change, not a broadened
   SQL exception in this lane.

2. **Own auth/permissions.** Add ordered `Modules/Government/config/az-guard.php`
   and corresponding config record, following the existing SchoolOrg fragment:
   `panels => [Government\Authorization\GovPanelProvider::class]`, null default,
   strict panels, no package prune scheduler. Retain default Principal runtime
   auth; do not configure Identity ORM. Keep local GovPermission,
   GovPermissionCatalog, MinistryOfficialRole and MinistryContextualRoleGrantSource.
   Preserve current approved verification/nonrevoked/unexpired membership tests
   and the `gov`/`ministry` context checks; do not grant platform wildcard or
   infer authority from school/read-model data. Record the existing singleton
   and grant-source tag. Probe actual package panel/permission discovery with
   zero queries; `permissionsFor` remains local SQL execution, not boot proof.
   Include actual package bindings/providers/console commands in trace and
   their role-specific records; package discovery is not an all-provider fallback.

3. **Bindings and default make.** Record all 16 register() sites with original
   scope and A1 IDs. Own `MinistryJurisdictionEvaluator`, SQL guard,
   `GovSourceRegistry` and `PayloadSchemaValidator` can remain constructible
   without foreign resolution (GovSourceRegistry's `::class` source keys are
   exact nonloading sites, not export permission). Add the exact Opis package
   record and request the bounded projection root condition change below;
   fresh lock projection is required for active PayloadSchemaValidator
   resolution. Foreign-dependent factory admission
   must happen before auto-resolution of constructors. Never probe only an
   unavailable stand-in when the concrete class can still be auto-built by a
   different default make path. Add owner-method admission before effects for
   direct calls/alternate aliases as applicable; do not use catch(Throwable)
   to turn dependencies into a generic unavailable result.

4. **FSM topology and per-callback admission.** Use
   `Edufy\Kernel\StateMachine\StateMachineRegistrar` for boot registration,
   not stateful `StateMachinePort`. Existing machine has no constructor and
   already builds the twelve vetting transitions plus two membership edges
   lazily. Keep the single PHP definition list, all names/from/to, creation
   `gov_vetting.submit`, both subject names, and membership carrier fields
   `is_active/revoked_at`; do not regenerate business rules as JSON. Capture
   actual registrar snapshot and invoke every registered guard/policy/action,
   creation factory, carrier read/changes through its real registry surface.
   Admission precedes `app(MinistryVettingGuard/Policy/ProcessHandler)` and all
   date/query/effectful callback work if that callback needs a pending port.
   Pure carrier transforms and guards with no dependency remain local. Make
   concrete MinistryVettingGuard SettingsPort and AccountReader optional lazy
   dependencies, preserving existing named/direct injection. Its default make
   and direct new perform no foreign DI. Direct creation() admits
   government.vetting.execute before basis/date validation, AccountReader
   resolution or MinistryStaffVerification query. Direct expiry() admits new
   government.vetting.guard_expiry (owner platform, reason
   B4_settings_protocol_pending) before settings resolution or date work.
   basis()/approval()/generation()/heldCase() remain local pure validation;
   preserve their current rules. Move the machine guard resolver inside only
   those match arms that call a guard; default-true edges must not resolve Guard
   before match. Policy
   `system/applicant` currently share a constructor with AccountReader:
   split collaborator resolution lazily so they do not instantiate Identity
   just to execute their local rule. Preserve the actual Kernel TenantContext
   (source-local no-I/O TenantContextResolver), with existing context checks
   and finally restoration; no foreign Platform tenant implementation is used.
   Stateful FSM/prescreen execution remains explicitly pending; do not make
   fake tenant/settings/prescreen services. Complete instance ledger: twelve
   transition guards local, six system + two applicant policies local, four
   reviewer policies pending, twelve actions pending; creation guard/policy/
   action pending; two membership guards + system policy local, reviewer policy
   and two actions pending; two carrier transforms local. Exactly **47 business
   callback instances** (25 local,22 pending) plus one local creation factory.
   Invoke every stored instance, not representative callbacks, and direct
   default make/new/creation/expiry on Guard and local/pending Policy methods.
   Policy creation/reviewer direct methods admit government.vetting.execute
   before AccountReader or local membership/query access; system/applicant keep
   current local Kernel tenant and actor checks with no Identity resolution.

5. **Own geography/settings.** Keep Country/Region/Ministry local morph map.
   Country/region authorization currently queries its local model *before*
   SchoolReader resolution. For the school-dependent branch, admit
   `government.settings.school_reference` before even the local query; this
   is required for zero DB effects when pending. Retain the local platform/
   missing-ID behavior and region-parent callback, including existing lock
   behavior, without issuing any query at registration. `$model` has the exact
   finite producer map `{country: Country, region: Region}`; retain producer
   witness rather than treating it as arbitrary dynamic inert PHP. The
   EloquentTerritoryReader local reader becomes constructible only after the
   exact two-declaration decision below. No School provider/query is admitted.

6. **Files and lifecycle registration.** Use local AttachmentRegistrar with
   the existing MinistryStaffVerification visibility factory; admission
   `government.files.verification_visibility` precedes make of the concrete
   callback. Files execution/K2 is pending. Use local lifecycle registration
   registrar after the exact generic purge trait decision below is resolved;
   retain `gov_ministry_staff`, `gov_staff_verifications`,
   `gov_showcase_vitrine`, MinistryStaff policy and all retention-basis text.
   Change owner registration helpers to accept LifecycleRegistrar instead of
   DataLifecycleRegistry. Current policy file loads a foreign generic trait;
   replacing the parameter alone cannot prove isolated boot. Resolve
   RetentionDays lazily on purge, with named admission before its resolution
   or SQL; preserve revoked_membership_only and effective_retention filters.
   Preserve local retain verdicts; stateful purge/erasure dispatch stays named
   pending before query, while model/mechanism/settingKey/guards stay local.

7. **Existing product/event/job/container admission.** Introduce small owner
   composition helpers/factories and explicit unavailable capabilities for
   existing entrypoints in the table below. Require readiness before foreign
   DI, DB transactions/queries, serialization/failure hooks/network/events.
   Keep G1 authority reads local and preserve existing action bodies behind
   admission; do not implement G1 history/denorm migration or rebuild school
   aggregates here. Existing event metadata declares
   `gov.recalculate_ministry_stats` listener; it is not currently registered
   in provider and requires common event-loader integration. Register it only
   through accepted actual loader, with consumer admission before listener
   constructor. Do not claim a direct listener method proves event delivery.

8. **Full owner ledger, without pretending acceptance.** Rescan current
   shipped bytes using the pinned target source scanner; retain exact file/
   syntactic-site IDs, spans, roles, producer/enclosing symbols and source
   hashes. Classify declaration, boot, active-resolution, exact nonloading
   markers and admitted pending body separately. Reconcile all 85 A1
   candidates: provider loads/config/schema metadata, concrete binding and
   registration records, deferred container/callback sites, same-owner model
   relations, lexical false positives such as Carbon::instance, and the
   currently absent conditional routes path. The latter gets a source-backed
   absent/disabled disposition, not an invented route. A1 calls inside bodies
   are not duplicate active registrations. Unknown dynamics remain pending.

9. **Independent target checks.** Prepare four separate actual provider
   fixtures (HTTP/worker/scheduler/console), fresh Composer projection from
   current `composer.lock` through `invoke_projection(plan/finalize/inspect,
   toolchain='target')`. Copy only exact selected lock package sources and
   regenerate Composer autoload; no manually written vendor surrogate.
   Use `scripts/hybrid/artifacts.py::target_php` and the pinned image
   `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
   Capture actual PHP/Composer versions, immutable toolchain, source/classmap/
   lock/composition/runner hashes, logs, traps and role snapshots. Its helper
   enforces project read-only/network none/bounded writable output/no ports.
   No development DB or global Docker inspection. Capture baseline failures
   before fixing boot; target tests and fixtures are not run in this detail.

## Direct service dispositions and Opis projection prerequisite

The outer capability guards are insufficient for independently constructed
owner services. These are explicit additional source-ledger/probe recipes:

| Actual identity and scope | Constructor/default/direct disposition and method entry |
| --- | --- |
| Existing scoped JurisdictionFilter, proposed record government.binding.JurisdictionFilter, A1 registration-6eedf6c7cd84384f49be | Active local construction with actual Kernel TenantContext/TenantContextResolver, which has no I/O or foreign provider; preserve context restoration and both schoolInMinistryOn()/jurisdictionPairsForSchoolOn() methods as active Government history reads. Queries target only Government SchoolMinistryHistory; preserve ministry/date predicates, strictInnerJoin behavior and scoped query boundaries. No projection or foreign tenant capability is inferred from a dashboard gate. Default make/new and direct method query-boundary witnesses prove no foreign autoload; actual SQL results remain untested here. |
| Existing scoped AggregateSuppressor, proposed record government.binding.AggregateSuppressor, A1 registration-9b65f5cca8208e81db86 | Active local construction/default make/new with optional lazy SettingsPort preserving named/direct injection and secondarySuppressionEnabled. Both effectiveThreshold() and suppressRow() admit government.aggregate.settings, owner platform, reason B4_settings_protocol_pending, before Kernel tenant callback, settings resolution or date/query work. Preserve effectiveThreshold parsing, threshold, primary suppression and secondary lexicographic tie-break; admission does not replace those rules with fake settings. |
| Existing auto-buildable GovernmentEvents, explicit recipe auto:Government\\Application\\Ministry\\GovernmentEvents (no current provider binding/A1 binding ID) | Preserve auto-resolution identity; optional lazy EventBus/EventRegistry, actual Kernel TenantContext only. Default make/build/new resolve no foreign event implementation. Direct schoolJurisdictionChanged() admits government.jurisdiction.change, owner government, reason C2_jurisdiction_outbox_protocol_pending, before resolving either port, creating SchoolJurisdictionChanged or publish. The same method gate applies with explicitly supplied collaborators; no new invented binding ID is attached to the original auto-resolution. |

Probe these actual services through default container make/build, explicit new
with current named parameters and injected direct methods. Pending probes require
exact capability envelope and zero collaborator/date/query/event/dispatch effects;
active local history read probes stop at the query trap and assert the correct
Government model/query boundary rather than reporting business SQL success.

Active PayloadSchemaValidator includes default factory/explicit constructor,
fromSchemaJson(), assertValid() and schemaVersion(), plus projected
`Modules/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json`.
Add exact Government fragment record `government.package.opis.json-schema`:
kind package, target/name opis/json-schema, all four processes, active,
capability null, a1_ids [], depends_on [], source
`vendor/opis/json-schema/composer.json`, SHA256
`c0c77dac2c0645ed842e998cc47bf00944623bfd140665a8b2cd562d3a191ce4`.
Request root's shared scope of exactly the `artifacts.py::refresh` Opis root
condition from `runtime == 'platform'` to
`runtime in {'platform','government'}`. No other runtime/package root/schema/lock
change is proposed. Current lock selects opis/json-schema 2.6.0, opis/string 2.1.0
and opis/uri 1.1.0; these facts do not pretend to be a measured projection closure.
Actual fresh target plan/finalize/inspect must select its complete lock closure,
generate autoload and validate real schema, malformed schema and invalid payload
without DB. The precise proposed record/root recipe and source hashes are retained
in `detail-common-move-recipes.json`; no projection was run for this amendment.

## Exact dependency decisions for the integrator

The exact proposed manifest entries, original_source/source SHA256, dependencies,
owners, consumer arrays, wire_ready=false and pending execution states are fully
enumerated in `artifacts/A2/government/detail-common-move-recipes.json`.
Implementation adds those seven entries to contracts.json after independent
recheck/root grant, without the artifact's planning-only proposed_only field.
Destinations/FQNs are fixed, not delegated to an implementation choice:

| Preserved FQN | Sole-source destination | Owner / consumers / dependencies |
| --- | --- | --- |
| SchoolOrg\Contracts\TerritoryReader | packages/contracts/government/src/TerritoryReader.php | government; government,school; TerritorySelection |
| SchoolOrg\Contracts\TerritorySelection | packages/contracts/government/src/TerritorySelection.php | government; government,school; no nonnative dependencies |
| Files\Contracts\AttachableVisibility | packages/contracts/files/src/AttachableVisibility.php | files; academy,commerce,files,government,moderation,school; FileData |
| Files\Contracts\FileData | packages/contracts/files/src/FileData.php | files; same six consumers; AttachmentKind,ScanStatus,FileVisibility plus native DateTimeImmutable |
| Files\Contracts\AttachmentKind | packages/contracts/files/src/AttachmentKind.php | files; same six consumers through FileData; no nonnative dependencies |
| Files\Contracts\ScanStatus | packages/contracts/files/src/ScanStatus.php | files; same six consumers through FileData; no nonnative dependencies |
| Files\Contracts\FileVisibility | packages/contracts/files/src/FileVisibility.php | files; same six consumers through FileData; no nonnative dependencies |

Territory export execution_state is C2_geography_reference_protocol_pending;
Files exports use B3_files_capability_protocol_pending. These states express wire
readiness, not a ban on Government's own local geography implementation. Preserve
original FQNs/bytes with one physical tracked source at each destination; remove
the original source and add these **exact seven files** plus the exact trait path
to root composer.json classmap. No PSR-4 namespace widening and no lock edit.
Trait goes in kernel.json as exact technical entry49, original/current/destination
hash `eebcd5867a8fb36d8731256eb2b7f9c8da3be69ae7b0e03b6adeea5ca12da021`,
owner kernel, business_logic_owner null, wire_export=false; Carbon/Eloquent lock
closure and existing Kernel RetentionResult are its exact dependencies. Retain
Platform normal-root availability under the same FQN. Root refreshes approved
derived artifacts/source pins separately. All consumer compositions need exact
export compatibility; these moves supply no executable port or product authority.

**Required for active territory declaration only (proposed Government owner):**
`SchoolOrg\Contracts\TerritoryReader::activePair(string,string): ?TerritorySelection`
and `SchoolOrg\Contracts\TerritorySelection` (four string constructor fields
countryId/regionId/countryCode/regionCode). These two are currently physically
under SchoolOrg and absent from reviewed exports. Retain FQNs and exact hashes
in the dependency artifact; one physical move after separate owner/consumer
review, explicit Government consumer classmap, wire_ready=false. No other
School source is needed to declare EloquentTerritoryReader. Historical FQN
does not make School a source of Government geographic authority. Set actual
owner Government: Government produces geography, School onboarding and the
root BootstrapCommand consume it. Future G1
API/schema ownership revision belongs to C2. Until root grants this dependency,
default TerritoryReader make must be explicitly pending before concrete load;
do not admit a raw foreign module path into the fixture and call it closed.

**Proposed exact Files-owned visibility declaration closure:** AttachableVisibility
depends on FileData; FileData uses AttachmentKind, ScanStatus, FileVisibility
and native DateTimeImmutable. Exactly five Files declarations, captured with
bytes/hashes, would suffice for compatibility; canAttach is an additional
existing Government method, absent from AttachableVisibility. These exports
must undergo separate exact owner/consumer review before a sole-source physical
move and explicit classmap/manifest update. They are not required for a
visibility factory stopped before concrete autoload. Include Files itself as
a consumer after the move. FileData's boundTo method is compatibility behavior,
not an authorization/wire guarantee. ReplaceAttachments/ResolveDownload ports
are execution dependencies; Files provider/storage/callbacks stay absent.

**Conditional Notifications declaration closure:** RegisterCategories implements
CategoryRegistrar; its method references CategoryRegistry. Conservative exact
signature/body closure is CategoryRegistrar, CategoryRegistry,
CategoryDefinition, CategoryKey, NotificationChannel, NotificationCategory.
CategoryDefinition/CategoryKey contain validation; do not silently export them
as pure wire DTOs. No exports requested. Notifications registration factory/
metadata admission must stop before this class autoload. Category send/emit
owner/protocol remains Notifications-owned and must use the common accepted
category registry loading mechanism, not a Government-only substitute.

**Concrete lifecycle declaration repair proposal requiring exact shared review:**
`LocalLifecycleRegistry::register()` calls `is_subclass_of(policy, RetentionPolicy)`
before storing metadata. Loading MinistryStaffRetentionPolicy from the current
multi-class handler file loads
`Platform\Infrastructure\Lifecycle\Concerns\PurgesRowsByRetentionDays`,
which is not Kernel48. Actual trait source was inspected: it accepts modelClass,
days, at, timestampColumn and optional owner extraFilter, constructs the cutoff
query, counts/deletes and returns existing Kernel RetentionResult. It has no
settings, domain rules, registry or captured state. Propose a **byte-identical
sole-source move** to
`packages/kernel/src/Platform/Infrastructure/Lifecycle/Concerns/PurgesRowsByRetentionDays.php`,
retaining FQN, as explicit 49th technical Kernel file. Capture actual exact
hash/source/consumer lines in the dependency artifacts; do not copy it or add
a Platform provider. Independent peer + root must review genericity, all
consumers and exact shared scope before any move. The owning Government policy
keeps days-setting choice, <=0 behavior, revoked_at cutoff and revoked-only
extraFilter. Make its RetentionDays resolver lazy, and admit named purge/erasure
before SQL. Registration can then use the existing local LifecycleRegistrar;
it does not require exporting DataLifecycleRegistry or awaiting the amended
generic witness protocol for this particular class declaration. The common
registry protocol review remains relevant to final source-gate evidence; its
revised detail is not implementation acceptance. If the exact move is declined,
this retention segment remains explicitly pending, with the common reviewed
inert witness protocol as an alternative; no copied purgeRows repair.

`detail-declaration-consumer-sites.json` captures every matching PHP line in
Modules/app/packages/config/routes, including imports, implementation clauses,
parameter/property/return types, ::class producers and tests, with source hashes.
It is lexical review evidence, not an AST completeness claim. Independent
review must resolve aliases/unqualified same-namespace references and assign
actual runtime consumers, including Files' own models/contracts/adapters and
enum-only users; imports alone do not authorize classmaps. The generic trait
consumers include Government, AiCore, ContentStudio, Marketplace and Platform;
the all-line artifact is authoritative input for checking the complete list.

Current lexical consumers (production files, tests retained separately):
TerritoryReader/Selection — Government, SchoolOrg and root BootstrapCommand
(reader only). AttachableVisibility and FileData — Files, Government,
Contingent, Journal, Clubs, Marketplace, Moderation; runtime consumers are
files/government/school/academy/commerce/moderation. AttachmentKind currently
Files-only; ScanStatus Files + Government; FileVisibility Files + Contingent +
Journal. Preserve these enum closures for every exported FileData consumer,
not just direct enum importers. Generic purge trait —
government/ai/content/commerce/platform. Its only nonnative declaration import
dependencies are CarbonImmutable, EloquentBuilder/Model (package lock closure)
and existing Kernel RetentionResult. TerritorySelection has no nonnative
dependency; TerritoryReader depends only on that DTO. Files closure has no
other nonnative dependencies. These observations constrain the exact move;
they do not register a foreign executable consumer in another owner tree.

Identity AccountReader/PlatformAdministratorDirectory, SchoolReader/
SchoolMinistryDenormWriter, actual `Journal\Contracts\SchoolAttestationCountsReader`
(School producer) and actual `Contingent\Contracts\PrescreenPort` (Moderation
producer) are constructor/body references, not permission to export their
entire namespaces. Principal auth is already runtime-local. Keep consumer
factories pending before those classes; no Identity User ORM export. Existing
Platform SettingsPort/RetentionDays/LifecycleSchoolDirectory are already exact
exports but execution readiness remains false. LifecycleSchoolDirectory is
School-owned despite its historical Platform FQN.

## Named pending operations and real surfaces

Names below are proposed **new explicit Government capability IDs** to record
in this owner fragment; they are not currently implemented or ready.

| Capability | Actual existing surface / reason |
| --- | --- |
| government.vetting.execute | MinistryVettingProcess default make and handler submit/fire/startPrescreen/applyModerationResolution/expire/submitAction/transitionAction/closeAction methods; FSM callbacks; Identity, Files, Moderation and Platform execution ports |
| government.vetting.guard_expiry | Direct MinistryVettingGuard expiry() before lazy SettingsPort/date work; owner platform, reason B4_settings_protocol_pending |
| government.aggregate.settings | Direct AggregateSuppressor effectiveThreshold()/suppressRow() before lazy settings/tenant callback; owner platform, reason B4_settings_protocol_pending |
| government.settings.school_reference | Stored country/region authorize callback with schoolId and platform=false; SchoolReader projection absent |
| government.territory.contract_declaration | TerritoryReader default make until exact two-declaration review/move; then own local reader active |
| government.files.verification_visibility | Actual AttachmentRegistrar stored visibility factory and alternate concrete make; missing Files declaration/auth execution closure |
| government.lifecycle.staff_retention | Actual lifecycle policy purge; declaration awaits exact generic trait move, stateful RetentionDays execution remains pending |
| government.lifecycle.staff_erasure | Actual lifecycle erasure dispatch; owner authorization/coordinator execution pending |
| government.school.daily_projection | MinistryDashboardBuilder buildRow; RebuildMinistryStatsDailyJob default make/run/recalculateSchool and actual gov.recalculate_ministry_stats event consumer; foreign Analytics/Contingent/SchoolOrg ORM and IncrementalWindow |
| government.school.contingent_projection | ContingentSnapshotBuilder default make/buildAnnual; BuildAnnualContingentSnapshotJob make/handle; school personal-row aggregates/Journal source and Platform dependencies |
| government.identity.ministry_context | MinistryContextRunner make/runForMinistry; currently Identity User ORM before authorization context |
| government.dashboard.read | MinistrySchoolDashboardReader make/read; current jurisdiction + Identity principal + audit dependency; authoritative jurisdiction must be rechecked by Government |
| government.contingent.export | ContingentSnapshotExporter make/exportRows/exportDocument; Identity ORM/audit/settings; local read models remain Government-owned, current jurisdiction recheck must survive future wiring |
| government.jurisdiction.change | ChangeSchoolJurisdiction default make/execute, SchoolJurisdictionService make/transfer and auto/default/direct GovernmentEvents schoolJurisdictionChanged(); old SchoolMinistryDenormWriter violates G1, outbox/audit wiring not ready; owner government, reason C2_jurisdiction_outbox_protocol_pending |
| government.membership.expire | Existing scheduler job + queued/sync worker/default handle and RevokeMinistryMembership path as applicable; admit before TenantContext/query/MinistryVettingProcess resolution, no successful ack |
| government.notifications.category | RegisterCategories make/register via actual accepted category loading mechanism; no foreign Notifications declarations/provider |
| government.perimeter.discovery | GovernmentPerimeterModelList models/isForbiddenModel/scanForViolations without explicit modelsOverride; dynamic foreign file scanning/class_exists/new is not inert |

Do not block the entire provider with government.business. Admit only the named
operation which needs an unresolved dependency; preserve pure Gov permission,
allowlist, form/schema helpers, local retain verdicts and FSM/carrier topology.
Perimeter `scanForViolations` with explicit supplied modelsOverride is a local
pure helper; keep it. Dynamic discovery needs a separately reviewed exact
published perimeter manifest or unavailable admission; no guessed foreign set.

## A1 mapping anchors and acceptance cases

Exact 85-ID evidence is the source of mapping; main anchors are provider
`registration-17660134b2f299f215da`, migrations `registration-25d2573d2f375bb69d00`,
FSM vetting/creation/membership `registration-32d990b98059ae7f3603`,
`registration-5e063824b9ebadd40f17`, `registration-d52953d9d6dee37c8d30`,
attachment `registration-0506787fde445aa10707`, schedule
`registration-48b855c14fa86abfe7ac`, morph `registration-cc44c6d446b348df988b`,
settings authorize/parents `registration-f68b6efd9ea0afb3017b` /
`registration-16bf2e60bcecbb918e1d`, connection listener
`registration-51c570013bbc6fabe484`, SQL callback
`registration-8891e3090985a696fce3`, event consumer metadata
`registration-ac6371033c82e797418a`, absent conditional routes
`registration-77cc1eee34b83d88f7ab`. New owner auth config has no invented A1 ID.

Four provider receipts must name actual active and deferred records, package
registrations, tagged source, all FSM callback sites and migrator/scheduler
role differences. Cold/cached final 112 boots belong to A2.5 and are not these
bounded fixtures. Source closure needs exact AST inventory on projected bytes
and staged verifier; arbitrary expected-array/proof JSON is not acceptance.

For each pending real surface: exact CapabilityUnavailable operation/owner/
reason, foreign files physically absent, classloader findFile false, **zero
foreign autoload attempts**, DB/network/dispatch/serialization and callback/
constructor/failure effects. Include alternate container aliases/concrete
auto-resolution, all registered callbacks, expiry queued/sync retry/failure
paths, scheduler invocation before queue delivery, real event loader delivery
and category dispatch only when their common mechanism exists. Record unresolved
mechanism cases as pending, not a direct-method substitute. Pure SQL guard is
tested with a supplied unconnected Connection; rejected denorm SQL remains
rejected and no connection is opened. Test Geography local query semantics only
later with authorized isolated DB; no fake successful rows now.

Negatives: remove a file/site/A1 mapping or callback witness; stale source/hash;
foreign file/class/provider injection; wrong envelope; constructor/callback/
serialize/failure sentinel before admission; duplicate listener attachments;
schedule/migration leakage; Identity panel/model configuration leakage. Require
fail-closed results and preserve mutation output. Independent reviewer must
challenge same-owner behavior and G1 authority, callback-before-constructor
ordering, lifecycle/autoload dependency, actual loader provenance and source
coverage completeness.

## Commands actually run / next gate

Read-only pwd/git-root/status and targeted cat/rg/sed/Python inspection ran
successfully. `python3 .../artifacts/A2/government/capture-detail.py` exited 0:
78 PHP files and 85 Government A1 candidates. Some targeted path reads revealed
missing guessed paths (config/azguard.php and Kernel purge trait); corrected
using exact current paths above. No PHP boot/test/Composer projection/scanner/
DB check ran, and none is reported passed. Final whitespace/hash checks are
recorded in detail-checks.json after writing this document.

Next gate: independent review of this detail, root decision on exact territory
declarations, exact Files closure and generic purge trait move. Then implement the
reviewed bounded owner tasks, record actual provider receipts and separately
review implementation. Full Government source/behavior/release remain pending.
