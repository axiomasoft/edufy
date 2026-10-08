# A2 small profiles — implementation report

2026-10-08. Scope follows the independently reviewed `A2-small-profiles-detail.md` and `A2-small-profiles-detail-review.md`. This implementation remains a bounded A2 checkpoint; it does not accept any owner source status.

## Changes

- Tutoring retains its actual empty skeleton provider and only the Learning HTTP/console roles. No route, migration, worker, or product behavior was added.
- Showcase now registers its real state-machine declarations and status-write bypass through `StateMachineRegistrar`, and its real retention/erasure metadata through `LifecycleRegistrar`. FSM edge names and both creation edges are preserved. Execution callbacks require `public.showcase.state_machine_execution` before collaborators or effects.
- The public `/showcase/{slug}` controller action remains the registered route action. `RequirePrivateSiteLookup` runs before Laravel constructs the controller and requires `public.showcase.private_site_lookup`; the registered route is HTTP-only.
- Enrollment policy captures lazy reader resolvers. SchoolOrg/Identity access and the site query on the staff registration path follow `public.showcase.enrollment_authorization` admission.
- Retention and erasure classes retain pure metadata while capturing execution dependencies lazily. Their methods require named capabilities before resolving `TombstoneRetentionRunner` or `DataLifecycleRegistry`, before `forEachContext`, and before model queries.
- The Showcase SQL guard stays attached to the `ConnectionEstablished` event’s supplied connection; no database connection is created at boot. Showcase migrations register only in console. The existing `showcase` view namespace remains registered and view rendering remains pending.
- Admin remains empty: no module provider, route, or migration was introduced.

## Source and fragment evidence

- `Modules/Tutoring/src/TutoringServiceProvider.php` — `11b6c7a8cda8fdef49f50ced0e49e102b431571255474385fac038cdb8de71b9`
- `Modules/Showcase/src/ShowcaseServiceProvider.php` — `53b6e1bdd167a2b792159567f70fca73866c99c40581e14e09c5b72f19dc4bdc`
- `Modules/Showcase/routes.php` — `a6461b4ab5f79ae5305e8c1279b7a47fe42499750f369f8990de1109707e9c9b`
- `Modules/Showcase/src/Http/Middleware/RequirePrivateSiteLookup.php` — `d9a598e1ed8bdcef35b74bef10372f977bd18313cb8fc2ff440448eca1a7005f`
- `Modules/Showcase/src/Domain/Fsm/EnrollmentRequestMachine.php` — `a748f0f1961646abdd9beef3d58250c01f4b152bbd49202ea6e6c6fa973c912d`
- `Modules/Showcase/src/Domain/Fsm/Policies/EnrollmentRequestPolicy.php` — `9c32e9231d22a35599d27ed5da87be4ef7b1628099bb979b81e33e1e8f6b7544`
- `Modules/Showcase/src/Infrastructure/Erasure/ShowcaseErasureHandler.php` — `6fb0eef9fe9a83e768e1e4bf63cfaabc46a19fa5132315530939c4d3cff7afea`
- `Modules/Showcase/src/Infrastructure/Lifecycle/EnrollmentRequestRetentionPolicy.php` — `a6ee7a151ff016ede2200efddb97b5a6cf63538ef2499ecf4c44b1ea191ae928`
- `architecture/composition/learning.json` — `d9f75d2c216586ad48317c63486ad30c6e6b6e479bd982a745145e5c2762b13b`
- `architecture/composition/public.json` — `d5f42de6e296bd47855b09110eda500ca035f0a6df8e13027a7e895c7d31b968`
- `architecture/composition/admin.json` — `e225692ea95c5e73c7fa8e9a8fddc5b819de5fede3360a902c7e05eed6326df8`

The public fragment maps the real provider, two bindings, route and middleware, FSM declaration/creation/status-write-bypass registrations, supplied-connection listener, lifecycle declarations, and console migration path. Learning and Admin fragments remain their reviewed skeleton/empty surfaces. The view namespace is retained as explicitly unattributed because the current schema has no view namespace kind; it contributes no claim to full provider/trace equality.

The staged project projection contains 6,041 hashed files and 73 locked packages from a fresh target Composer plan/finalize/inspect using the current worktree and the exact `laravel/framework` root. It is not an immutable commit artifact. The target AST scan inventoried 46 Tutoring/Showcase PHP files and 706 syntactic sites; its result SHA-256 is ``83cb4ca298b4c67fe056b250fc75ae78dee74c1b15c2045bd35b02e863231776`. This is raw inventory only: site dispositions, exact source-edge closure, and all 15 owner source states remain pending.

## Checks actually run

- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/small-profiles/prepare-fixture.py` — exit 0; fresh target Composer projection; 6,041 file hashes, 73 packages.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/small-profiles/run-probes.py` — exit 0; seven isolated target-role runs passed (PHP 8.5.8, Laravel 13.31.0, image `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`, network disabled, read-only repository, bounded evidence output). Per-role literal argv, exits, logs, and hashes are in `artifacts/A2/small-profiles/target-role-checks.json`.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/small-profiles/run-lint.py` — exit 0; eight changed/critical owner PHP files pass target PHP lint. Receipt: `artifacts/A2/small-profiles/lint-checks.json`.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/small-profiles/scan-owner-sources.py` — exit 0; raw owner AST inventory only, receipt: `artifacts/A2/small-profiles/source-inventory-receipt.json`.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/small-profiles/verify-fragment-sources.py` — exit 0; all 14 fragment source/A1 links and staged owner PHP hashes match, receipt: `artifacts/A2/small-profiles/fragment-source-checks.json`.
- `python3 scripts/hybrid/catalog.py check` — exit 0 (`A1_catalog_consistency_only`; it does not certify A2 source closure).
- `git diff --check -- Modules/Tutoring Modules/Showcase architecture/composition/learning.json architecture/composition/public.json architecture/composition/admin.json` — exit 0.
- `python3 scripts/hybrid/composition.py --allow-pending` — exit 1: `Compiled manifest stale: composition`. Shared compiled derivatives were left untouched under the assigned ownership boundary, so this produced no fragment acceptance.

The seven passing target roles are: Learning HTTP/console; Public HTTP/worker/console; Admin HTTP/console. Receipts show the real owner provider set for Learning/Public, zero Admin owner providers, no Public scheduler, Public migrations only in console, the original FSM topology and creation edges, lifecycle metadata, and the SQL callback attached to a supplied connection. Public HTTP dispatch reaches the registered route and returns the exact `public.showcase.private_site_lookup` unavailable envelope before controller construction. Policy and lifecycle `make`, `build`, direct `new`, and injected resolver witnesses return their named unavailable result before resolver/query boundaries. All recorded resolver/query/callback/dispatch counters and foreign-autoload attempts are zero; foreign Identity/SchoolOrg/Platform module files are absent from the staged tree.

## Remaining limits and review request

- Exact declaration closure for unexported Platform lifecycle execution declarations, remaining foreign types, and every syntactic site still needs the whole-source gate. The exact contract manifest export set was used; no foreign module source or blanket export was added.
- View namespace attribution remains pending because the frozen fragment schema has no matching kind, and runtime view rendering remains pending.
- These probes do not prove full source closure, 15 final trees, 56 compositions, or 112 cold/cached boots. No source status was changed; all 15 remain pending.

Please independently challenge the fragment-to-registration mapping, role/process receipts, route middleware admission order, lifecycle/FSM zero-effect witnesses, and the explicitly pending view/source sites before root integration. No commit was made.
