# A2 Government — bounded owner implementation

2026-10-09. Author `cheap_government_owner`. **Implementation and scoped target
evidence ready for separate independent review.** This delivers the accepted
Government detail and root's exact shared grants. It does not accept the complete
Government source gate, C2 business behavior, release or the whole A2 program.

Government's actual provider now registers its own FSM/attachment/lifecycle/
settings metadata with local registrars, retains its GovPanel/permissions and
local history authority, and opens no DB connection at boot. Own migration path
is console-only; the existing expiry job is scheduled only for scheduler.
ConnectionEstablished attaches the unchanged denorm SQL guard to supplied
connections once, including already-created connections without creating one.
Government has no product routes or commands; none were invented.

The existing singleton grant source now resolves its authorization context
manager lazily in the current scope, so a retained singleton cannot reuse a
previous scope's ministry context. Existing current membership, expiry,
revocation and approved-verification rules stay in that source. A real
forgetScopedInstances regression proves it reads the new empty context.

Every actual stored FSM callback is exercised: **25 local / 22 pending business
instances**, plus the real creation factory. The twelve vetting edges, two
membership edges, names/from/to and carrier rules remain the same PHP definitions.
Pure default guards do not instantiate Guard. Guard/Policy/settings/event helpers
retain named/direct collaborator injection but use lazy defaulted unions to avoid
Laravel Container::build resolving ports before the constructor. Named admission
also occurs at direct pending method entry. No fake port supplies success.

The provider's exact global beforeResolving callback rejects the finite
GovernmentOperations target map before Laravel's typed callback is_subclass_of
checks. An early target experiment found the typed-hook variant autoloading the
absent Notifications interface before its own callback; the owner global hook
removes that ordering defect. Mandatory Notifications class declaration still
awaits the actual common category loader; it is never loaded in these probes.
Own boot validates the exact single GovPanel before AzGuard's class_exists loop;
the owner fragment orders AzGuard core after Government provider. Closed-panel
injection now rejects with zero foreign autoload attempts.

## Exact shared changes

Seven byte-identical contract declarations have one physical source each under
`packages/contracts/government/src/` (TerritoryReader/Selection, retained legacy
SchoolOrg FQNs, owner Government) and `packages/contracts/files/src/`
(AttachableVisibility/FileData/three enums, owner Files). Their seven exact
manifest entries keep wire_ready=false, pending execution states and transitive
consumer arrays including Files itself. No foreign provider/ORM is exported.

The generic PurgesRowsByRetentionDays trait moved byte-identically to the exact
Kernel path as entry49, retaining its FQN. Own Government retention policy keeps
its days setting, zero-days behavior and revoked_at/revoked-only filters; purge
and staff erasure admit named unavailable before settings or SQL. Pure retained
aggregate/verification verdicts and retention metadata stay active.

Root composer.json adds exactly eight reviewed file classmaps. composer.lock is
unchanged (`8e2ebb293e205c25b35e18534aff1db25a2dddde590b969a995baf2d0f658ce4`).
Existing nine contract entries remain unchanged. The original 48 Kernel entries
were unchanged at append; root subsequently owns its separately authorized
three registry source-hash refreshes. scripts/hybrid/artifacts.py changes only
the Opis root condition to include Government alongside Platform. Government's
fragment adds the exact active Opis package record; no broader package root or
schema/lock change occurred. Shared byte/blob/classmap/helper proofs are retained
in `shared-moves-receipt.json` and `shared-exact-checks.json`.

## Commands and actual evidence

All task paths are under Edufy. No skills, Swiss/Insiders, other-project source,
DB/.env, global Docker inventory or commits were used. Target runner
`scripts/hybrid/artifacts.py::target_php` validates resolved project-only mounts,
read-only container/root, network none and no ports before owned start. Pinned
image `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`
reports PHP8.5.8; existing target Composer projection uses Composer2.10.2.

Commands actually run, using `artifacts/A2/government/` scripts:

- `python3 update-fragment.py` emits the current owner fragment:83 records,
  33 A1 registration mappings,37 named capabilities. All85 original Government
  A1 candidates have retained explicit registration/body/metadata/absent-path/
  false-positive dispositions; final AST semantic attribution remains pending.
- `python3 prepare-fixture.py` runs fresh actual target Composer
  plan/finalize/inspect from current lock and exact Laravel/AzGuard/Opis roots:
  78 selected packages,6473 staged files. Only actual selected package sources
  are copied; Composer regenerates its autoload. No root-vendor map or handwritten
  optimized surrogate is used. This is explicitly a noncommit bounded tree.
- `python3 run-probes.py` invokes four separate actual RuntimeApplication/owner/
  package provider processes: **HTTP306, worker306, scheduler309, console310
  assertions, all exit0/stderr empty**. Each has all47 stored callback instances
  plus creation factory,112/112/113/113 named pending cases and zero foreign
  autoload/pending collaborator/DB/network/dispatch/serialization/failure effects.
- `python3 run-probes.py callback-stale`, `callback-missing`, `foreign-panel`:
  all three target mutation cases exit0 with the exact expected rejection and
  zero foreign autoload. Missing/stale registration is rejected during real boot.
- `python3 scan-and-lint.py`: target scanner captures exact bytes/hash for all
  **81 current owner PHP files /1912 syntactic sites**, raw inventory with final
  dispositions explicitly pending; all **5834 projected PHP files** pass native
  TOKEN_PARSE without execution/autoload. Full projected byte inventory is retained.
- Scoped Python Git-blob/shared recipe checks pass; `git diff --check` passes.

Probe coverage includes actual make/build/concrete/new and injected direct
methods, local territory construction, Principal config, nested GovPanel and
grant tag, every FSM instance, stored visibility factory/direct visibility,
settings authorization, lifecycle metadata/retains/purge/erasure, supplied SQL
connection guard/idempotence, native job serialization/deserialization, dispatch/
dispatchSync and unavailable queue resolution. Scheduler uses actual
CallbackEvent::run with the real Foundation/Bus bindings; console uses the real
RuntimeConsoleKernel command selection and RuntimeConsoleApplication loader/run
for an existing declared pending package command. Interface build and direct
Notifications declaration load are not fabricated as usable entrypoints.

Three explicitly active JurisdictionFilter reads stop at a local model query
trap (strict branch, original strict=false school-only branch, pairs method).
These three expected trap attempts are recorded separately from zero pending
effects. No SQL result, RLS/grant, membership decision or export result is proved.
JurisdictionFilter's bytes exactly equal its original Git blob; G1 authority and
old denorm-write denial are retained. The old denorm write/change workflow stays
pending; no widened SQL exception or copied School aggregate business rule exists.

Durable evidence is indexed with current hashes in
`artifacts/A2/government/evidence-index.json`: actual role snapshots/logs,
projection receipts, source/AST inventories, shared proofs and mutation receipts.
The initial reporting-harness failure is retained separately; provisional success
counts from earlier source bytes are historical, not the final claims above.

## Open gates and independent review request

The raw81-file AST inventory and85-A1 ledger are not complete staged semantic
source acceptance. Dynamic helper/producer sites, event schema/consumer/category
loader provenance and legacy pending bodies still require the common source gate.
No actual common event/category delivery is claimed by direct-method tests.
All15 source statuses, final15 trees/56 compositions/112 cold/cached boots, A3
database proof and Government C2 behavior/release remain pending. School produces
aggregates; Identity/Files/Platform/Moderation protocols remain named unavailable.

Review these exact current owner/shared bytes and fresh projection independently:
challenge default/build/direct admission ordering, preservation of the25 local
callbacks and effective authority, scoped grant context freshness, real package/
console/scheduler provenance, exact eight sole-source moves, no foreign autoload,
and source inventory completeness/limits. Root owns common derivative refresh and
immutable source pins after acceptance; this author has released kernel.json and
does not edit another lane's KernelServiceProvider/registries/CompositionTrace.
