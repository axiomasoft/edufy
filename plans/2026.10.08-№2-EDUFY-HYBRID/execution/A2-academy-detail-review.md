# Academy A2 detail — independent review

2026-10-09. **Verdict: corrections required; no production source grant.**
Reviewed detail SHA-256:
`3aba20b5f7021d7f75810ab9dbb5266a9d3697e456ec82a5f43fb3b932b439b5`.
Root received AC-D1–D3 immediately and confirmed all three findings. The author
has not been assumed notified: root will assign a fresh bounded repair author.
Substantial corrected detail requires independent recheck before implementation.

This review owns only this report, `artifacts/A2/academy-detail-review/**` and
ignored `storage/hybrid/academy-detail-review/**`. Cwd/Git root is Edufy.
No product source, `.env`, application DB, skills, other project, global Docker,
commit or push was used. Other worktree changes were preserved. The one target
experiment used existing `scripts/hybrid/artifacts.py::target_php`, with its
validated readonly checkout, no network and helper-owned cleanup. There was no
application/provider boot or fresh Composer projection.

## AC-D1 — MAJOR: six model-reference migrations omit literal foreign FKs

Detail §10 and the pending-operation table mention six foreign-FK creation
migrations and six up/down bodies. Actual seventh cross-owner creation migration
`Modules/Clubs/database/migrations/2026_09_15_020000_create_org_club_staff_verifications_table.php`
has no foreign model import. Its `up()` first calls Schema::create at line14,
then declares literal FKs to `org_schools` (line19), `users` (line25) and
`idt_staff_verifications` (line29). `down()` calls Schema::dropIfExists at line42.
A six-file guard leaves direct calls to this seventh migration executable.
A common framework migrate guard cannot protect direct `up()`/`down()` calls.

Correction: enumerate all nine migration files and both bodies. Include this
seventh file in pending pre-effect admission; separately classify the two local
DDL migrations. State whether their direct methods remain local or also await
A3, with an accurate capability reason. Keep original FKs and A1 data IDs.
Probe each pending direct body and the actual framework migrate entrypoint with
zero Schema/DB effects. The framework command needs its own preconnection gate;
it cannot rely on guards invoked after Migrator setup.

## AC-D2 — MAJOR: audience reader queries before pending reviewer authority

Detail §2 retains `ClubVettingAudienceReaderImpl` as constructible and describes
its SQL methods as local; the review-authority family only names policies and
reviewerIds. Actual
`Modules/Clubs/src/Infrastructure/Vetting/ClubVettingAudienceReaderImpl.php::recipientIds()`
queries verification and clubStaff at line24 before `policy->reviewerIds()` at
line32. This branch executes for submitted/in_review, revoked resolution, and
approved school clubs. Adding admission only inside reviewerIds leaves DB work
before the pending authority outcome.

Correction: add this concrete method and its contract binding to the finite
operation/branch map. Pending reviewer paths must admit before the initial
verification lookup. Approved depends on a school fact currently obtained by
that query, so the detail must explicitly settle this branch rather than
pretend it can already determine external vs school before lookup. Retain
invalid status/resolution denial, applicant-only local branches, local
constructibility, immutable event-status semantics and applicant ownership.
Probe actual direct/default/injected method paths and both container targets;
local SQL branches reach an explicit DB trap, not fabricated rows or foreign facts.

## AC-D3 — MAJOR: public Container::build bypasses beforeResolving

Detail §§2–3 proposes global beforeResolving for finite pending targets and
make/new/method probes; it does not cover public build and does not enumerate
lazy constructor rewrites beyond FSM collaborators. Actual Laravel
`vendor/laravel/framework/src/Illuminate/Container/Container.php` invokes
beforeResolving only in `resolve()` (line915). `build()` (line1131) reflects
constructor dependencies directly. Current CalendarFilter requires foreign
SchoolOrg ScheduleSource, and writers/materializer/overlap/attendance classes
also have required collaborator types. A method admission or guarded abstract
factory cannot protect this path.

Independent target repro uses the actual Container and actual CalendarFilter,
actual CapabilityUnavailable, and a foreign autoload trap. No invented interface
or collaborator implementation is defined. PHP8.5.8 results:

| Path | Owner admissions | Foreign autoload attempts | Outcome |
| --- | --- | --- | --- |
| make(CalendarFilter) | 1 | 0 | named academy.sessions.calendar unavailable |
| build(CalendarFilter) | 0 | 1: SchoolOrg Contracts ScheduleSource | foreign autoload trap |

Correction: explicitly include build, concrete/abstract/alias/default make,
direct default new, and direct supplied-dependency method calls in the finite
matrix. Enumerate every constructor requiring a rewrite, including pending
writers/materializer/overlap/calendar/attendance and detector paths, rather than
the four FSM helpers alone. Use actual optional/lazy dependencies with admission
before resolution, or obtain a separately reviewed common build admission lease.
Preserve existing explicit named injection. Laravel's optional dependency
behavior itself needs target verification before relying on it. A constructor
factory throwing early is not direct method evidence.

## Verified source facts and preservation constraints

Independent byte checks match all98 Clubs PHP files:72src,16database,10tests.
The original A1 subsets match exact records and input hashes:114registration
candidates,331code links,201data links. These units are not runtime record totals.
The recorded topology runner hash matches; its stdout contains18ordinary edges,
three creation edges,63guard/policy/action instances and zero callback executions.
Source independently confirms6membership and12vetting ordinary edges, plus
request/submit/fast-track creations. This is topology evidence only.

Actual provider: seven original bindings/scopes, three commands, expiry-only
everyMinute/withoutOverlapping schedule, two FSM subjects, three creation
factories, one attachment descriptor, two retention contours covering seven
models, ConnectionEstablished write guard and migration directory. There are
no present routes/controllers/jobs, Gate registration, morph registration or
category-helper invocation. MaterializeClubSessionsJob is a readonly service.
The JSON consumer mapping is not framework listener registration. Four role
separation, real commands, all63stored callbacks and all3factories are preserved
requirements; no UnavailableCommand substitute supplies that proof.

Local branch constraints match inspected source: membership service backtrace
guards; self-applicant success; vetted leadership; null-actor process close;
UUID/verdict/reason/generation/held-case checks; local vetting creation/applicant
rules; non-self-review/school equality; incomplete prescreen cannot approve;
finally cleanup and exact retention text. Required pending guard/policy
admission must precede initial lock/query. Existing catch(Throwable) in
startPrescreen and IsMinorStudent must not swallow CapabilityUnavailable.
CancelSession/HoldSession and local schedule/upsert/reconciliation behavior
remain local. SQL-bearing local callbacks are not zero-I/O pure.

The command aggregates nine findings from eight detector classes. Three direct
detectors have foreign SQL (`users`, `org_calendar_days`,
`idt_school_enrollments`) and require admission before now/SQL, as the detail
states. Five other classes contain six local query methods. No current Commerce
call exists; is_paid and optional Social are readiness/catalog facts only.

All six proposed Notifications declarations match exact source bytes and form
the stated interface/VO/enum closure. CategoryRegistry is an interface; no
registry implementation/provider/body export is warranted. Export remains a
Notifications-owner/root prerequisite, not granted by this review. The existing
five Files declarations and Kernel49/contracts16 are preserved, wire pending.

## Common prerequisites and exact prospective scope

Current Kernel has actual StateMachineRegistrar::register/registerCreation,
AttachmentRegistrar::register and LifecycleRegistrar::registerErasure matching
the proposed replacements. CompositionManifest::requireCapability is real.
There is currently **no LocalEventConsumerRegistrar** in Kernel/runtime. Hold
the event schema/consumer integration until root supplies an independently
accepted concrete API/lease. EventRegistry has no local registration method;
its global scanner/foreign-handler reflection is not a substitute. Do not
invent an owner registrar to declare this dependency closed.

RuntimeApplication::handleCommand and RuntimeConsoleKernel::call already
perform requireOperation before parent invocation, but an accepted actual
migrate record/entrypoint/preconnection harness is still absent. Common files,
Kernel/schema/Composer/manifests and exports remain root-owned. Revised SL-D1/
SL-D2 source-load acceptance is also unresolved. Owner implementation cannot
claim final source acceptance from these prerequisites.

`artifacts/A2/academy-detail-review/candidate-source-scope.json` lists **33 exact
prospective owner paths** with current hashes or null for two proposed new
composition classes:26Clubs src paths plus seven cross-owner migrations.
It explicitly sets source_grant=false. It also inventories all nine migrations
and identifies root-only `architecture/composition/academy.json`. The two local
DDL files require an explicit detail disposition before any extension of that
candidate scope. No whole Modules directory, unchanged FSM definitions,
foreign business body or common bootstrap file is leased. After repair/recheck,
root issues the final exact lease; this candidate is not authorization.

## Checks and durable hashes

Executed: cwd/Git verification, bounded source reads/rg, independent
`python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/academy-detail-review/source-check.py`
(eight source/receipt consistency checks PASS), and existing target_php with
`artifacts/A2/academy-detail-review/build-probe.php` (exit0; successful defect
reproduction). The helper validates scoped mounts/network and cleans only its
own tooling project. No app tests, DB, Composer projection or provider boot ran.

| Artifact | SHA-256 |
| --- | --- |
| source-check.py | fc50afde5bb5edb1a6049d14490b3bd415cd294a33e22cb29ce2a233bba8a812 |
| source-checks.json | 70eaf5920e41bc0ab27151267eaa51678356eb9b915690b8fd256bcb141498f1 |
| build-probe.php | 4db283af3ac2197a34f5fde9ce602413dc233263b4ba2b8696596be6d81bcd0d |
| build-target-receipt.json | d80647aa95ad47f042bff8eced48db19461e316636ff0577337311a9d59c2467 |
| build-target.stdout | f039c7c76a8d7221d04690b969fd46b78c3e75b2b7393702f46d03b17d3322e4 |

Source hashes for every Clubs input and inspected common dependency are in
source-checks.json; target stderr is empty. Candidate scope hashes bind the
prospective paths but do not assert permission. These findings concern detail
correctness only. All15owner source states remain pending; source closure,
15final trees,56compositions and112actual boots remain unaccepted.
