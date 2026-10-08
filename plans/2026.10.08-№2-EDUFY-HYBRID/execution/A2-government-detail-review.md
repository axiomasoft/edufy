# A2 Government — independent detail review

2026-10-09. **MAJOR: amendments required before implementation.** This is a
non-author, source-only review of `A2-government-detail.md`, SHA256
`be8fb20f8115f4df03c6eec8ef90246a96f832f2ff0b18473c587682b41bf48c`.
No skill file or non-Edufy file was read or applied. The separate source-findings
document was read as observations, never as acceptance authority; all conclusions
below were checked against current Edufy source. No PHP boot, Composer projection,
DB check, mutation or runtime acceptance is claimed.

## Required amendments

1. **Guard constructor and complete FSM callback dispositions.** The detail
   explicitly makes Policy AccountReader lazy, but omits Guard's equally eager
   `SettingsPort` and `AccountReader` constructor. Actual
   `MinistryVettingMachine::guard()` resolves Guard before its match, including
   default-true branches and pure generation/heldCase paths. Require lazy optional
   collaborators for the concrete Guard, preserving named/direct injection, and
   explicit admission in `creation()` before basis/date work, Identity resolution
   or the local verification query; `expiry()` must admit before settings or date
   work. A callback guard alone does not protect direct default make/new/method.
   Keep basis/approval local date-validation behavior and generation/heldCase
   rules; do not make all guards unavailable merely to bypass constructors.
   Record which callbacks are local and which need the pending capability.
   The actual topology has 36 callbacks across twelve vetting transitions, three
   creation callbacks, six membership callbacks and two carrier callbacks: 47
   business callback instances, plus the provider's creation-factory callback.
   Invoke every instance through actual stored registrar surfaces, including
   default-true branches; a single guard/policy/action exemplar is insufficient.

2. **Direct service surfaces need explicit dispositions.** The detail table
   covers outer dashboard/jurisdiction operations but not all independently
   resolvable objects:
   - Scoped `JurisdictionFilter` takes the Kernel TenantContext and both public
     methods reach local SchoolMinistryHistory queries. Explicitly choose local
     construction with query-boundary witnesses, or a named pending method gate;
     preserve Government history authority, ministry/date predicates and existing
     strictInnerJoin behavior. Do not infer closure from a dashboard outer gate.
   - Scoped `AggregateSuppressor` requires SettingsPort in its constructor;
     `effectiveThreshold()` runs the platform tenant callback and settings read,
     and `suppressRow()` calls it before its local algorithm. Specify lazy settings
     and exact admission before tenant/settings access for default make and
     injected direct methods. Preserve threshold and secondary tie-break rules.
   - `Application/Ministry/GovernmentEvents` is auto-buildable outside any provider
     binding. Its constructor requires EventBus/EventRegistry/TenantContext, and
     `schoolJurisdictionChanged()` constructs a DomainEvent before publish.
     Specify concrete default make and direct injected method admission before
     these collaborators, event construction or publication. The existing proposed
     `government.jurisdiction.change` capability can cover this exact surface;
     an outer ChangeSchoolJurisdiction gate alone cannot.
   Include each actual record identity or explicit auto-resolution recipe, owner,
   unavailable reason, and method name in the amended detail and probe plan.

3. **Active schema validator requires a real Government package root.** Provider
   already binds PayloadSchemaValidator to `new Validator`; the class itself has
   direct constructor, `fromSchemaJson()`, `assertValid()` and `schemaVersion()`.
   `artifacts.py::refresh` currently appends `opis/json-schema` only for platform.
   Government's current fragment has no Opis package record. The package catalog's
   Government consumer entry does not add it to a projection. Recommend root grant
   of exactly the condition `runtime in {'platform', 'government'}` at this root
   selection, plus a Government package record using the existing schema shape:
   `government.package.opis.json-schema`, kind package, target/name
   `opis/json-schema`, all four processes, active/capability null, a1_ids empty,
   depends_on empty, source `vendor/opis/json-schema/composer.json` SHA256
   `c0c77dac2c0645ed842e998cc47bf00944623bfd140665a8b2cd562d3a191ce4`.
   This is technical-library closure, with no product provider/network permission.
   Current lock selects Opis json-schema 2.6.0, string 2.1.0 and uri 1.1.0.
   Use actual fresh target Composer plan/finalize/inspect to establish the complete
   selected closure; these three observations are not a fabricated package count.
   Include the owner schema JSON in projected source_files and exercise validation
   of actual schema plus malformed/invalid input with no DB. No generic owner-root
   widening, package/schema rewrite or lock change is justified.

4. **Finish exact shared move recipes before grant.** The seven declarations and
   trait are source-backed, but the detail leaves territory destination/classmap
   mapping and some exact export entries to a later decision. Record actual
   destinations, owners, original_source/current source hashes, dependencies,
   consumer arrays, wire_ready=false and pending execution states in the amended
   detail. Root then grants exact shared paths; owner must not move or copy them
   independently. No DTO export changes authority or supplies an executable port.
   Correct lexical names: actual handler imports
   `Contingent\Contracts\PrescreenPort` (Moderation producer), and actual snapshot
   builder imports `Journal\Contracts\SchoolAttestationCountsReader` (School
   producer). Preserve these FQNs rather than writing nonexistent declaration names.

## Independently verified bounded scope

All 78 current Government PHP files match captured hashes and the captured set
exactly; no omitted PHP file. All 85 captured A1 records equal the current manifest
records with consumer_module Government, including original expression/source
fields. All captured declaration bytes/hashes match current files. This is lexical
planning validation, not the required final AST source gate.

The actual provider has the described 16 register sites, source tag, twelve
vetting/two membership transitions, creation factory, attachment factory,
schedule, morphs, settings/parents callbacks, connection listener and four
lifecycle registrations. Its eager `DB::connection()` must be removed as planned.
Role migrations/schedule isolation, supplied-connection guard attachment and
idempotence are necessary; no implicit SQL connection is acceptable as boot proof.

Exact declaration closure is sound, subject to amendment/grant:

| Declaration closure | Independently checked runtime consumers |
| --- | --- |
| TerritoryReader + TerritorySelection | government, school; root BootstrapCommand separately consumes reader |
| AttachableVisibility + FileData + AttachmentKind + ScanStatus + FileVisibility | files, government, school, academy, commerce, moderation |
| Generic PurgesRowsByRetentionDays trait | government, ai, content, commerce; preserve original platform availability |

TerritoryReader signature needs only TerritorySelection; its four strings have no
nonnative dependency. Government produces geography despite legacy SchoolOrg FQN.
School's EnsureSchool is an actual consumer, not an import guessed from a name.
Root BootstrapCommand is excluded from current artifact source inventory; preserve
its normal-root compatibility and separately keep unsupported invocation pending.
Do not invent a BootstrapCommand runtime profile to satisfy this review.

Files declarations include own Files same-namespace references, not only imports.
Direct production file counts (including declaration files) are visibility 11,
FileData 25, AttachmentKind 6, ScanStatus 9, FileVisibility 8. FileData references
all three enums, so every FileData consumer needs that full transitive closure,
even when the direct enum importer set is smaller. FileData::boundTo behavior and
native DateTimeImmutable remain intact; canAttach is an extra Government method,
not part of AttachableVisibility. No Notifications export is needed for a factory
stopped before its implementation loads.

The trait contains only the supplied modelClass/days/at/timestampColumn/optional
extraFilter purge algorithm; imports are CarbonImmutable, Eloquent Builder/Model
and already-Kernel RetentionResult. Its hash is
`eebcd5867a8fb36d8731256eb2b7f9c8da3be69ae7b0e03b6adeea5ca12da021`.
The six actual importing production files are Government MinistryStaff handler,
AiCore Crisis/DerivedArtifacts/KnowledgeMap policies, ContentStudio KbPretraining
policy and Marketplace AuthorProfile handler. A sole-source byte-identical move
to the proposed Kernel49 path is justified for declaration compatibility, not
purge execution acceptance. Owner policy keeps lazy RetentionDays, revoked-only
filter and setting semantics; retain-only lifecycle verdict stays local.

## Commands and limits

Ran scoped pwd/Git status, cat/sed/rg of the named owner/contract/trait sources,
composition/schema/artifacts reader, package/contract/profile manifests and lock;
Python independently recomputed inventory/declaration hashes, exact A1 equality,
production lexical consumer counts and profile mapping. Two initially guessed
read paths were absent; corrected using rg --files. No source file, common helper,
manifest or owner implementation was edited by this review.

Reviewed detail hash above; current lock hash
`8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4`;
artifacts.py hash `dd2bd1ea78cf27535a6f82683c4d4d2eaead50e7dedc5ad7d61b8d54b054b59c`.
Implementation remains held until amended detail review and root exact grants.
All whole-source, queue/event loader, Government behavior and release gates remain
pending; direct methods cannot substitute for actual delivery/serialization/failure
mechanism proof.
