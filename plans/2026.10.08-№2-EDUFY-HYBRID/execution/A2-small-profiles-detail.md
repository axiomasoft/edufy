# A2 — detail: learning, public, admin owner fragments

2026-10-08. Detail only; no implementation, tests, DB access, or source-status
change. Git root is `/home/vostrikov/projects/edufy`, branch
`feat/edufy-hybrid-2026-10-08`, worktree clean at inspection. The active status
is A2 in progress at the second cheap batch checkpoint. All 15 owner source
states remain pending; accepted 15-tree artifacts and 112 process receipts do
not exist.

## Scope and fixed contracts

Owned implementation paths are exactly:

- `Modules/Tutoring/**`
- `Modules/Showcase/**`
- `architecture/composition/learning.json`
- `architecture/composition/public.json`
- `architecture/composition/admin.json`
- this lane's plan execution/evidence files

The common integrator retains `app/Runtime/**`, `bootstrap/**`, root routes and
configuration, `artisan`, `public/index.php`, `packages/kernel/**`, shared
manifests, Composer, and Docker. Do not commit. Leave all source statuses
pending until the whole source gate succeeds.

Frozen profile contracts: learning owns only Tutoring, HTTP+console, and keeps
the actual skeleton provider without manufactured product or worker behavior.
Public owns Showcase, HTTP+worker+console, no scheduler, local pages/read
models/routes and its real owner registrations; private owner lookup remains
pending. Admin has no module/provider, HTTP+console, no Identity provider or
AzGuard grant, no domain-table ownership, and Principal/owner APIs unavailable
until exact contracts exist. A pending operation must reach a named unavailable
result before foreign resolution/effects through its real registered entrypoint.

Relevant frozen registration APIs exist in the current tree:
`Edufy\\Kernel\\StateMachine\\StateMachineRegistrar`,
`Edufy\\Kernel\\Lifecycle\\LifecycleRegistrar`,
`Edufy\\Kernel\\Attachments\\AttachmentRegistrar`,
`Edufy\\Kernel\\Lifecycle\\RetentionReaderRegistrar`, and the concrete
local registries with snapshots. Do not duplicate FSM rules in JSON. Shared
registrar interfaces do not authorize loading another owner's provider/source.

## Current owner evidence and exact gaps

### Learning / Tutoring

`learning.json` currently contains the real
`Tutoring\\TutoringServiceProvider` record for HTTP+console, with
`depends_on=["kernel.registrars"]`, plus `learning.business` unavailable. Its
source hash `11b6c7a8cda8fdef49f50ced0e49e102b431571255474385fac038cdb8de71b9`
matches the inspected provider bytes. The module tree contains only
`CONTEXT.md` and that provider. There is no module route file, migration
directory, or contracts file. The provider's guarded route/migration loads
therefore currently register nothing, and `register()` is empty. The expected
owner registration set is empty; acceptance still requires an actual
HTTP/console provider invocation receipt and source/site coverage proving this
against staged bytes. Preserve the provider and skeleton exactly unless that
evidence finds a concrete source defect.

### Public / Showcase

`public.json` currently records the real Showcase provider for HTTP/worker/
console and one migration path; the provider hash
`256e2b8b328244ee4b1af4489bdbda04163f57a94e853d21aa2e6b862a0bcfe8` matches
the inspected source. The tree has a real `/showcase/{slug}` route, migrations,
view namespace, local `ShowcaseWriterContract` and `EnrollmentFunnelReader`
bindings, an `enrollment_request` state machine and two creation edges, a
`finalizeActivation` state-write bypass declaration, a `ConnectionEstablished`
SQL-guard listener, retention and erasure declarations. The fragment currently
accounts only for provider and migrations, so actual route/binding/FSM/lifecycle
and callback registrations need exact record IDs and invocation attribution.
The view namespace has no dedicated `kind` in the current composition schema;
integrator must confirm its existing attribution mechanism rather than add a
new common schema here.

The provider currently resolves `StateMachinePort`,
`EnrollmentRequestMachine`, `StateMachineRegistry`, and
`DataLifecycleRegistry` in `boot()`. The latter is declared at
`Modules/Platform/src/Contracts/DataLifecycleRegistry.php`, outside the
one-module public artifact and not among the current Kernel local registrar
interfaces. `LifecycleRegistrar` records declarations but does not provide
`forEachContext`, retention execution, or erasure execution. This is a hard
integration dependency: before implementation, the integrator/reviewer must
identify a reviewed exact contract export or keep the relevant operation
explicitly pending before any Platform class resolution. Do not include the
Platform provider/models or invent a replacement business implementation.
Also verify that every used `Platform\\Contracts` class resolves from an
exact shipped Kernel export in the public classmap; the FQN alone is not proof.

Provider invocation must not eagerly build unsafe action/policy/runtime
collaborators. Local descriptors and snapshots must preserve actual transition
names/topology and avoid invoking factories during registration. Keep the SQL
guard listener local and prove its callback is deferred to a real connection
event; do not resolve a DB connection during boot. Preserve actual public route
and migration paths.

### Admin

`admin.json` is empty except `admin.business` unavailable. This correctly has no
synthetic provider. Current root web route is the generic framework `/`
welcome route; health comes from shared `routes/health.php`; root API and
console route files contain no owner routes/commands. No concrete Admin BFF
route/command was found in the inspected source. Keep fragment empty unless
integrator identifies an existing BFF-owned entrypoint. Prove the HTTP/console
composition has zero Admin module providers/owner registrations; do not claim a
Provider invocation for a provider that does not exist.

## Required checks and evidence

These are acceptance targets, not checks run by this detail pass:

1. Run `python3 scripts/hybrid/catalog.py check` and
   `python3 scripts/hybrid/composition.py`; the latter currently rejects while
   source-edge closure is pending, so record that limitation rather than
   treating a fragment-only result as acceptance.
2. Against immutable staged owner bytes, inventory every shipped PHP path/hash
   including zero-reference files and every syntactic site; require exact
   equality of stable site IDs/spans/roles/resolved symbols and dispositions.
   Include negative removal/mutation cases. Unknown/dynamic targets remain
   pending.
3. Probe actual separate processes: learning HTTP+console; public
   HTTP+worker+console; admin HTTP+console. Record toolchain and trace hashes,
   providers, bindings, routes, middleware, events, commands, migrations,
   deferred registrars/snapshots, loaded classes, included files, autoload
   attempts, and all effects. Assert no public scheduler and no Admin owner
   provider. Learning's empty set needs an invocation receipt, not an assumed
   empty list.
4. For each real pending public operation, invoke its actual route/command/
   event/job/container entrypoint and prove named unavailable before foreign
   file/class resolution and before constructor/callback/serialization/DB/
   network/dispatch effects. Include relevant alternate/failure paths. Direct
   calls to a capability guard or fake handler are insufficient.
5. Use isolated staged trees with foreign sources absent and effect traps. No
   dev DB, Redis, network, or data-changing tests. The full final tree/matrix
   and 112 actual cold/cached boots remain an integrated A2 gate, not something
   these three owner probes can close alone.

Pinned target documented by `execution/A2-bootstrap-report.md` is image digest
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`, PHP
8.5.8 / Laravel 13.31.0, Compose `network_mode:none`, read-only repository,
bounded output overlay. The recorded command uses
`docker/compose.hybrid-tooling.yaml` plus the existing
`storage/hybrid/a2-bootstrap-tooling/override.json` and runs only existing
bootstrap fixtures; it does not yet implement owner probes or the proposed
`verify-composition --all --cold --cached` command. Adaptation/entrypoint for
owner-specific probes is an integrator dependency; do not claim the old
bootstrap fixture is owner evidence.

## Detail review and implementation gate

Before code changes, independent detail review must confirm: the exact public
record IDs and source ownership for every real registration; treatment of the
view namespace; the exported-contract/pending boundary for
`DataLifecycleRegistry` and other Platform FQNs; the unchanged Admin empty
surface; and concrete probe entrypoints/output schema using the pinned helper.
After that review, implementation remains limited to the owned paths above,
followed by an independent implementation review. No check was run and no
implementation review is requested by this detail artifact.
