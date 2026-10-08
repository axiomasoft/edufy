# A2 Government — source findings only

2026-10-08. **No acceptance verdict.** Root requested source inputs only after
this agent inadvertently read an external listed skill contrary to the explicit
Edufy-only/no-Swiss scope. That read invalidates this agent as the independent
detail acceptance reviewer. No skill workflow was executed, no production source
was changed, and no runtime/DB/network/Docker/Composer probe ran. A distinct
Edufy-only independent review remains required before implementation.

Authority read: AGENTS, ACTIVE, current status/handoff/contracts, third/fourth
batch maps and `A2-government-detail.md`. Current owner code and narrow shared
declaration consumers were inspected directly. No history reconstruction.
`artifacts/A2/government-detail-review/facts.json` contains exact source hashes
and line text for each reference below, the reviewed detail hash, and independent
inventory consistency checks. These are static facts, not staged source evidence.

## Constructor and direct-call facts for the next reviewer

1. **Pure Guard methods share foreign constructor requirements.**
   `Modules/Government/src/Domain/Fsm/Guards/MinistryVettingGuard.php:15` requires
   SettingsPort and AccountReader. `generation` (70), `heldCase` (79), `basis`
   (20) and `approval` (59) do not use those collaborators; `creation` (36)
   uses AccountReader and owner SQL, while `expiry` (45) uses SettingsPort.
   `MinistryVettingMachine.php:62` resolves this Guard before its match, even
   for default-true transition guards. Creation also resolves it at line 19.
   Detail task 4 explicitly asks for lazy Policy resolution but does not spell
   out the corresponding Guard change. The next reviewer should settle whether
   the intended pure Guard paths stay callable without AccountReader/SettingsPort
   resolution, and require callback/direct-make witnesses for that decision.
   Moving only the Policy collaborator does not change the Guard constructor.

2. **Direct effectful helper surfaces need an explicit disposition.**
   Provider lines 56–57 separately register JurisdictionFilter and
   AggregateSuppressor. They are not named directly in the pending operations
   table, although detail task 3 broadly mentions owner-method admission.
   AggregateSuppressor constructor lines 19–23 requires SettingsPort;
   `effectiveThreshold` (25–34) resolves `gov.aggregate_suppression_k`, and
   `suppressRow` (41–47) calls it. Direct container make or injected/direct calls
   do not pass through MinistryDashboardBuilder admission.

   JurisdictionFilter is locally constructible: its only constructor collaborator
   is TenantContext (17), already bound to the physical Kernel resolver in
   `packages/kernel/src/KernelServiceProvider.php:94`. The resolver lines 37–67
   only validate/change/restore local context; they do not open SQL connections
   or load a Platform provider. Filter methods `schoolInMinistryOn` (21–43) and
   `jurisdictionPairsForSchoolOn` (49–67) do query Government history. Clarify
   whether those direct local reads are active or named pending, and test that
   disposition independently of guarded outer dashboard/reporting callers.
   Do not characterize Kernel TenantContext as foreign executable code.

3. **Direct publisher is separate from the guarded action.**
   `Application/Ministry/GovernmentEvents.php:14–18` requires EventBus,
   EventRegistry and Kernel TenantContext; `schoolJurisdictionChanged` (20–35)
   constructs/publishes an event. The pending table names ChangeSchoolJurisdiction
   and SchoolJurisdictionService, but does not explicitly name this directly
   auto-buildable publisher/method. The next review can require an exact mapping
   to `government.jurisdiction.change` or another operation before EventBus/
   EventRegistry constructor resolution and publishing. An action-only factory
   guard cannot cover a separately resolved/injected GovernmentEvents.

4. **Use exact foreign declaration FQNs in evidence.**
   ProcessHandler imports `Contingent\Contracts\PrescreenPort` at line 7,
   not `Moderation\Contracts\PrescreenPort`. The actual Moderation adapter
   implements that Contingent declaration (`PrescreenPortAdapter.php:11–22`)
   and depends on AiCore/Billing. ContingentSnapshotBuilder imports
   `Journal\Contracts\SchoolAttestationCountsReader` at line 20, not a
   SchoolOrg declaration. Detail lines 258–260 group these as School/Moderation
   references. Producer/runtime ownership may differ from historical namespace,
   but fixtures/negative loader checks must use actual FQNs and source paths;
   broad namespace exports are not justified.

## Other directly observed source boundaries

- Provider boot currently resolves StateMachinePort (69), AttachableRegistry
  (74), Schedule (75), and DataLifecycleRegistry (122), and calls DB::connection
  (110). Schedule and migrations have no current process condition. Detail
  proposes registrar replacement, scheduler-only expiry, console-only migrations,
  and supplied-connection attachment; these are future changes, not observations
  of a closed four-role provider.
- FSM source has twelve vetting definitions (29–40), three creation callbacks
  (19–21), two membership edges (87–94), and two carrier callbacks (79–80).
  Static expansion yields 47 business callback instances, plus the stored
  provider creation factory (provider 72). Membership date guards (88/92)
  are separate callbacks. No callbacks were executed by this agent.
- Policy constructor includes AccountReader and Kernel TenantContext (15).
  `system` (51) and `applicant` (37) only use local context/actor data;
  `reviewer` (45) uses AccountReader. Detail must distinguish pure context
  evaluation from Identity execution when testing the intended lazy repair.
- Country/region settings authorization issues local SQL before SchoolReader
  (provider 84/91), region parents issue local SQL (99–104), and registration
  loops use the finite Country/Region producer map (82). No callback ran.
- LocalLifecycleRegistry register validates the policy with `is_subclass_of`
  (`packages/kernel/src/Lifecycle/LocalLifecycleRegistry.php:29`), loading the
  policy declaration. MinistryStaffRetentionPolicy uses the foreign generic
  trait (handler 34), and constructor requires RetentionDays (36). Its purge
  preserves setting choice, days <= 0 return, `revoked_at` cutoff and revoked-only
  extra filter (60–72). Its erasure handler executes delete (81–83); both local
  retain handlers return retain reports without SQL.
- MinistryJurisdictionEvaluator reads only Government SchoolMinistryHistory
  (25–34). The old SchoolJurisdictionService writes history and calls foreign
  SchoolMinistryDenormWriter (13/42). This is a pending G1 change path, not a
  source of projection authority. No authorization or history behavior was tested.
- The expiry class implements ShouldQueue (16) and inherits framework dispatch,
  interaction and serialization traits (18); handle resolves tenant then queries
  memberships (22–26). The existing listener validates envelope then computes
  dates/calls its job (listener 18–30). Neither scheduled queue delivery nor
  actual common event-loader delivery was observed.
- AzGuard package providers actually register commands under `runningInConsole`;
  core optionally registers prune scheduling. The reviewed School config sets
  strict panels, null default and prune false. Government config is a future
  task. Worker/scheduler command differences require actual role receipts.

## Exact dependency proposal facts; no shared scope grant

All captured owner hashes (78/78), proposed declaration hashes/bytes, and captured
consumer line texts/hashes match current source. The checks establish freshness
only. They do not prove AST coverage or authorize a move.

- TerritoryReader/Selection: exactly two declarations; Reader return type is
  Selection, and Selection has four string fields. Actual geographic producer
  is Government EloquentTerritoryReader, with local Country/Region queries
  (16–22); SchoolOrg onboarding and root BootstrapCommand consume it. Source
  consumers are Government, SchoolOrg, and app (Reader only). Root's proposed
  Government ownership with retained SchoolOrg FQNs needs explicit sole-source
  move/classmap/consumer manifest scope; no School provider is necessary.
- Files: AttachableVisibility references FileData; FileData references three
  enums and native DateTimeImmutable. The five captured declarations match
  current source. Actual direct production consumers of Visibility/FileData:
  Files, Government, Contingent, Journal, Clubs, Marketplace and Moderation.
  All FileData consumers need its enum closure even when they do not directly
  import enums. Files itself must consume the moved Files-owned declarations.
  The source capture lists direct enum users separately; that list alone is not
  the transitive consumer grant. Government canAttach is absent from the interface.
- PurgesRowsByRetentionDays: current hash
  `eebcd5867a8fb36d8731256eb2b7f9c8da3be69ae7b0e03b6adeea5ca12da021`.
  Trait lines 15–32 accept model/time/column/extraFilter, derive cutoff, build
  query and count/delete. No setting or ministry rule is encoded there.
  Captured callers: Government, AiCore, ContentStudio and Marketplace; Platform
  appears because it physically contains the declaration. Byte-identical
  FQN-preserving Kernel49 proposal needs integrator-owned kernel manifest,
  physical source/classmap and consumer matrix scope. Government policy remains
  owner of filters/settings, and executable purge remains separately pending.

No new dependency/export/default-make authorization is issued here. The exact
proposals and consumer inventory are inputs to root and a fresh reviewer.
Notifications declaration closure remains unrequested; no foreign business
provider, copied rule, tenant/settings surrogate or successful pending operation
is implied. All fifteen source states and whole A2 remain pending.

## Checks and limits

Only pwd/Gitroot/status, targeted source/document reads, lexical searches and
Python byte/hash comparisons ran. Missing guessed paths were corrected to
actual source paths. Own output is this document and `facts.json`; no source,
manifest, status or existing detail file was changed by this agent. No commit.
Next action belongs to root: fresh independent Edufy-only detail review using
these facts as inputs, then explicit shared scope decisions before owner edits.
