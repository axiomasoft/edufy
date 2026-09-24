# P3.3 — module runner evidence

Date: 2026-09-24. Revision at measurement: `d9d2b35` plus the current
uncommitted plan work. Environment: Linux 7.0.0-31 x86_64, PHP 8.5.8,
PostgreSQL 16.14, Pest 5.0.4. The isolated target was
`edufy_p3_module_a_test` with storage under
`storage/framework/testing/runs/p3_module_a`.

## Result

`make test-module MODULE=<Name>` is a guarded, fail-closed entrypoint. It
accepts only names from the machine-readable module registry, builds one
PHPUnit manifest from registered suites, lists IDs and executes that same
manifest once, then compares discovery IDs with runtime preparation events
and the JUnit case count. Real paths and IDs are deduplicated. Empty,
unregistered, duplicate, failing-child, warning, risky, failure and mismatched
ID outcomes are red. `--parallel` is rejected until process-token isolation is
proved.

The generated manifest uses deterministic file order. Transaction-based tests
run before files using `DatabaseMigrations`; otherwise a migration test can
replace the shared schema underneath a later transaction test. This does not
parallelize or hide any ID.

| Command | Paths | IDs | Assertions | Preflight | Discovery | Run | Exit |
|:--|--:|--:|--:|--:|--:|--:|--:|
| `MODULE=Contingent` warm | 35 | 196 | 1,223 | 0.191 s | 0.393 s | 323.990 s | 0 |
| `MODULE=Contingent INCLUDE_CONSUMERS=1` warm | 160 | 831 | 3,225 | 0.181 s | 0.423 s | 546.985 s | 0 |
| `MODULE=Identity` warm | 8 | 20 | 96 | 0.474 s | 0.927 s | 102.666 s | 0 |

All three green runs had equal discovery/runtime ID sets, no duplicate IDs,
no skipped tests, no PHPUnit warnings or risky tests. Pest printed an
informational notice that TIA was unavailable because pcov/Xdebug was absent;
TIA is not used as completeness evidence.

The first measured Contingent diagnostic (cold relative to this work) ran
373.20 s and exposed two failures among 196 IDs. The first consumer diagnostic
ran 573.696 s and exposed nine failures among 831 IDs. Those failures were not
hidden by retry: they identified deterministic schema-reset ordering, fixture
events unrelated to the asserted behavior, and concurrency workers hard-coded
to the retired `edufy_test` target. Focused repairs were proven separately
(22 tests, 176 assertions) before the complete green reruns above.

## Selection and consumer map

Direct Contingent selection combines:

- `Modules/Contingent/tests/**/*Test.php`;
- `tests/Feature/Contingent/**/*Test.php`;
- `tests/Integration/Contingent/**/*Test.php`;
- `tests/Arch/CompletedTransferDetectorQueryTest.php` and
  `tests/Arch/Inv95CoordinatorIsNotMembershipTest.php`, with explicit
  cross-cutting ownership reasons.

`INCLUDE_CONSUMERS=1` added every registered test under the direct reverse
dependencies `Moderation`, `Journal`, `Social`, `Clubs`, `Messenger`,
`Marketplace`, `Showcase`, `ContentStudio`, `Analytics`, and `Government`.
Each emitted path carries the reason
`registry reverse depends_on: <Consumer> -> Contingent`. The expansion also
added:

- `tests/Feature/Notifications/DurableDeliveryTest.php` — explicit P3.2
  `notify.route_event` delivery consumer;
- `tests/Feature/Notifications/Routing/EventRoutingRegistryTest.php` —
  explicit transfer-event routing contract consumer;
- `tests/Architecture/MarketplaceBiometricBoundaryTest.php` — explicit
  Marketplace cross-cutting ownership.

The measured consumer delta was 125 paths (160 total minus 35 direct). The
selector prints every concrete path and reason before execution; selection is
derived from current registered `*Test.php` files, so this document records
the stable roots and exceptions rather than freezing a second 125-entry file
inventory that would immediately drift.

This is not a completeness claim for reflection, runtime registration or
other unknown dynamic relationships. For those changes the fallback remains
the broader guarded `make test`.

## Negative and supporting evidence

- `MODULE=NoSuchModule` returned make exit 2 before test discovery and printed
  the exact registry allowlist.
- `MODULE=Identity ARGS=--parallel` returned make exit 2 before test discovery
  with the process-token isolation explanation.
- `tests/Unit/Testing/ModuleTestSelectionTest.php`: 7 tests, 17 assertions,
  exit 0; covers empty/unknown, unregistered directory, real-path and ID
  duplicates, deterministic migration ordering, normalization and exact child
  exit propagation.
- `tests/Arch/ExecutionDiscoveryContractTest.php` is green and proves both
  architecture directories, the Make target and the shared manifest/list/run
  contract. The stale archived D246 carrier was removed from
  `ClubVettingContractsTest`; its current FSM-22 carrier is green.
- Full `--testsuite=Arch`: 77 passed / 2 failed. The failures belong to
  pre-existing dirty installation work: new production seeder PSR-4 roots are
  not represented by the current module-root-only assertion, and
  `app/Console/Commands/BootstrapCommand.php` conflicts with the old
  bootstrap-only app assertion. P3.3-specific architecture checks passed; this
  item did not overwrite that work.

## Performance decision and next slices

The Foundation §7 `≤ 10 s` warmed small-module target is **RED**:
Contingent took 323.990 s and Identity 102.666 s. The consumer sweep also
exceeds the `≤ 5 min` preliminary PR target at 546.985 s, although that
target requires a fixed CI runner and warm caches and therefore is not adopted
as a gate here.

The main measured cause is migration-based isolation: each
`DatabaseMigrations` data set performs a full schema cycle, producing
10–20-second individual cases. Real multi-process commit/race/delivery tests
also intentionally cost roughly 10–20 seconds each. The runner is correct but
the selected Contingent set is not a "small module" tier.

P4 should replace manually maintained cross-cutting ownership where the code
graph can prove it and reconcile module/bootstrap architecture assertions with
the installation slice. P7 should split pure/transaction/DDL/concurrency tiers,
measure boot, schema, seeding and test bodies separately, and set CI budgets on
a fixed runner. Parallel execution remains closed until every process receives
an isolated DB, storage, queue and cache token.
