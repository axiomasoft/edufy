# A2 school — independent bounded detail review

2026-10-08. Reviewer `cheap_symbol_resolver` owns source scanner work, not the
school implementation. Root explicitly requested this peer review. Read the
school detail/prompt, R1/R3 contracts, actual five providers, Contingent
EnrollmentMachine, Journal SubmissionMachine, Kernel registrar signatures,
current exact contract exports, and named candidate contract source files.
No Swiss Knife Man/Insiders access, tests/DB/Git mutations or acceptance claims.

**Verdict: bounded detail PASS with the execution constraints below.** S1/S2
and exact foreign-operation investigation may proceed. This is not approval
for blanket contract exports, source closure, school business readiness or A2.

Registrar interfaces match the proposal: AttachmentRegistrar accepts closures,
StateMachineRegistrar accepts actual edge arrays and a creation closure, and
local lifecycle registration remains separate from foreign execution. Journal
SubmissionMachine currently resolves JournalPolicy/JournalEvents in its
constructor, so constructor-safe transition description is a concrete repair.
ConnectionEstablished attachment must use the supplied connection; no eager
connection creation is needed to register guards. Preserve existing transition
names/from/to and callbacks, not replacement empty edges or descriptive strings.

Export dependencies are larger than the named interface list. Exact examples:
SchoolMembershipReader references SchoolMembershipData; AttachableVisibility
references FileData, which references AttachmentKind, ScanStatus and
FileVisibility; CategoryRegistrar references CategoryRegistry, whose signatures
reference CategoryDefinition, NotificationCategory and CategoryKey. These are
specific source closure requirements, not permission to copy whole Contracts
directories. Current contracts.json grants only SettingsPort to school.
Each proposed export needs exact original/copied source hash, owner, consumers,
dependencies, compatibility/execution state and root review. The next batch
must inspect each transitive DTO/enum source for executable foreign behavior.
Local compatibility PHP DTOs cannot be labelled wire-ready merely because they
are in Contracts; R1 forbids Eloquent/closures/PHP object class names on wire.
An owner class that implements an absent interface cannot be made declaration
safe merely by a guard inside its method. Export or physically exclude that
surface with explicit pending disposition; do not load the foreign provider.

S3 must produce its promised exact operation/dependency inventory before
changing each admission. Keep school-local reads and authorization active where
provable. A top-level domain capability must not disable all local transitions
solely because some actions depend on a remote owner. Injected lazy closures
must run only after the named admission, including direct new/build/call paths;
constructor union types may still require exact declaration exports. Preserve
the moved SchoolOrg authorization owner and existing school-scoped rules,
without copying Identity account/admin/Government grants.

Meaningful role probes must use actual providers and real registrar descriptors
in each applicable role, invoke each deferred callback/transition path, and
observe named unavailable before dependency/effect sentinels. Probe actual SQL
guard listener installation with a controlled connection only; it is not DB
execution or a production SQL invariant proof. Composition callback hashes and
lines must be regenerated from final bytes. Constructor/build/new, injectable
callback, alias/nested and direct method paths must be challenged where present.

Shared scanner will keep transformed unresolved callbacks pending. Source-side
function fallback improvements neither establish callback/container admission
nor declaration export availability. Existing staged gate supports audited
route/console mechanisms only; generic container/FSM/event callbacks still need
their own reviewed mechanisms. S5's bounded owner probe must explicitly retain
all source-owner statuses pending and report omitted mechanisms. No synthetic
probe may replace actual final tree/gate/promotion or cold/cached matrix.

Independent implementation review remains required for exact operation scope,
authorization preservation, descriptor topology, export closure, effects and
provider/composition equality after these changes.
