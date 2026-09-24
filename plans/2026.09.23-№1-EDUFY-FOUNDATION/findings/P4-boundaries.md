# P4.1 — module boundary inventory and guards

Date: 2026-09-24. Baseline revision: `d9d2b353b490` plus the preserved
working-tree overlay. Scope matches Deptrac: `Modules/*/src/**/*.php`;
module tests and historical migrations are classified separately.

## Baseline

The initial host Deptrac run was GREEN: 0 violations, 0 skipped, 0 uncovered,
6,505 allowed, 0 warnings and 0 errors. A source import census found 1,430
cross-module import occurrences:

- 1,132 imports through `Contracts` (68 consumer/provider pairs);
- 298 internal imports (43 consumer/provider pairs);
- 551 unique consumer/provider/symbol records in total, including 114 internal
  records. Repeated consumers of the same shared Platform symbol account for
  the difference between those 114 records and the 64 exact internal symbols
  frozen by the guard.

The executable exact-symbol baseline is
`tests/Fixtures/Arch/module-boundary-exceptions.php`. It contains 52
non-Platform internal symbols and these 12 shared Platform seams:
`BelongsToRelatedSchool`, `BelongsToSchool`, `DomainEventOutbox`,
`ModelSnapshot`, `RelatedSchoolRecord`, `PurgesRowsByRetentionDays`,
`ErasureSchoolQuery`, `TombstoneRetentionRunner`, `HasStateMachine`,
`NamedStateMachine`, `StateMachineRegistry`, and `ResolvedSetting`.

## Edge classes and decisions

| Edge class | Actual source | Decision and enforcement |
|:--|:--|:--|
| Contracts | registry `depends_on` plus real `use` statements | Allowed only when the provider is declared by the consumer. A new undeclared Contracts import fails `ModuleBoundaryGuardTest`. |
| Internal class | real `use` statements under module `src/` | Existing symbols are frozen exactly in the fixture manifest. A new symbol, including one on an already broad Deptrac pair, fails. No whole-module allowlist was added. |
| Service binding | `NotificationsServiceProvider` binds `Contingent\\Contracts\\TransferNotifier` to `Notifications\\Infrastructure\\TransferNotifier` | Kept as one explicit reverse port, not a general `Notifications → Contingent` dependency. P4.2 owns the production binding/effect proof. |
| Event subscriber | `contingent.transfer.completed` → `notify.route_event` → `RouteDomainEventListener` | Route exists. Delivery mechanics were proved in P3.2; payload/scope meaning remains P4.2. |
| SQL/table write | `ModuleRegistryReader::ownerOfTable()` plus PHPStan `TableOwnershipRule` | Exact registry owner wins over prefixes. `org_regions` is Government-owned. Foreign and dynamic writes fail; reads are not silently promoted to writes. |
| Migration/FK | migration writes are judged by the table altered or created | An owner migration may place a FK to a foreign table. The FK does not grant the owner module runtime write access to the referenced table. Fixture proof covers `jrn_marks` → `idt_student_transfers`. |
| Package | registry `packages` | One owner per package: Platform/statecraft, Identity/AzGuard, Billing/Tariffler, AiCore/AgenTools+Loqum+ControLLM, Moderation/ModKit, Social/SocKit, Messenger/Chatom. |

## Disputed boundaries

| Consumer → provider → symbol | Reason | Decision | Removal condition |
|:--|:--|:--|:--|
| Notifications → Contingent → `Contracts\\TransferNotifier` | The consumer implements a provider-owned callback port while Contingent calls only its own interface. | Keep exact reverse-contract exception and `TransferNotificationPort` Deptrac layer. No whole Contingent edge. | Replace only if P4.2 establishes a different versioned event/port contract. |
| Billing → SchoolOrg → `Domain\\Models\\School` | Five billing paths currently validate/resolve a school through the Eloquent model. | Narrowed from whole `SchoolOrg` to exact `SchoolOrgSchoolModel`; the base SchoolOrg layer excludes that token, so no overlap exists. | Add an owner `SchoolOrg\\Contracts` reader/reference and move all five callers, then remove the compatibility layer and manifest entry. |
| 18 consumers → Platform → 12 shared symbols | Tenancy, lifecycle, model snapshot and state-machine infrastructure are established cross-cutting seams. | Keep only the 12 exact symbols; any thirteenth internal symbol fails. Existing dedicated Deptrac layers remain authoritative. | Move a symbol to `Platform\\Contracts` when its interface can hide the implementation without weakening tenancy/lifecycle invariants. |
| 25 non-Platform legacy consumer/provider pairs → 52 exact symbols | Existing implementation predates strict Contracts-only enforcement; bulk rewriting would cross P4.1 scope and product behavior. | Freeze the exact symbols in the manifest. New symbols are forbidden even where Deptrac still carries a broad legacy pair. | Replace pair-by-pair with owner Contracts during the owning P5/P6 slice, then delete the corresponding exact manifest entries and broad Deptrac edge. |

The 25 non-Platform pairs are: `AiCore→Billing`, `Billing→SchoolOrg`,
`ContentStudio→AiCore/Billing/Identity/Moderation/SchoolOrg`,
`Contingent→SchoolOrg`,
`Government→Analytics/Contingent/Identity/SchoolOrg`,
`Marketplace→Billing/Identity/Moderation`,
`Messenger→Identity/Moderation`,
`Moderation→AiCore/Contingent/Identity`, `Showcase→Social`,
`Social→Contingent/Identity/SchoolOrg`, and `Timetable→SchoolOrg`.
Their exact symbols are the executable manifest rather than a second drifting
prose list.

## Guards and fixtures

`ModuleBoundaryGuardTest` scans every registered module source file. It derives
module identities from the JSON registry, permits declared Contracts imports,
permits the one reverse port, and compares internal imports with the exact
manifest. Group imports fail closed and must be expanded before attribution.
The isolated negative fixture
`Journal → Contingent\\Domain\\Models\\StudentTransfer` fails; the positive
`Journal → Contingent\\Contracts\\TransferNotifier` fixture passes because
Journal declares Contingent in `depends_on`. A separate group-import fixture
proves that syntax cannot bypass the guard.

`TableOwnershipRuleTest` now consumes two isolated fixtures. A Journal write to
`idt_student_transfers` returns `edufy.tableOwnership.foreign`; an owner write
to `jrn_marks` that adds a FK referencing `idt_student_transfers` passes.
Dynamic targets remain `edufy.tableOwnership.dynamic`.

The registry carrier exposed an older false positive: internal seeder PSR-4
roots (`Modules/<Name>/database/seeders/`) were treated as new product modules.
`ModuleTreeConsistency::unregisteredModulePsr4()` now implements the documented
contract literally and considers only `Modules/<Name>/src/`; its fixture proves
that a real `Modules/GhostMod/src/` still fails while a seeder namespace does
not.

## Validation evidence

All mutating test commands used the P2.1-owned resource
`edufy_p4_boundaries_a_test` and
`storage/framework/testing/runs/p4_boundaries_a`.

| Carrier | Result |
|:--|:--|
| `make test-env-create TEST_RUN_ID=p4_boundaries_a` + guarded preflight | exit 0; exact isolated DB/storage reported |
| `make test-env-destroy TEST_RUN_ID=p4_boundaries_a` | exit 0; owned storage removed and resources destroyed |
| `ModuleBoundaryGuardTest.php` | 2 tests, 4 assertions, exit 0 |
| `TableOwnershipRuleTest.php` | 5 tests, 35 assertions, exit 0 |
| `ModuleTreeConsistencyTest.php` + `ModuleRegistryConsistencyTest.php` repair proof | 13 tests, 319 assertions, exit 0 |
| final `ModuleRegistryConsistencyTest.php` | 8 tests, 314 assertions, exit 0 |
| combined four-file guard replay | 20 tests, 360 assertions, exit 0 |
| container Deptrac after exact-layer split | 0 violations, 0 skipped, 0 uncovered, 6,514 allowed, 0 warnings, 0 errors; exit 0 |
| scoped Pint, PHP syntax and `git diff --check` | exit 0; the deliberately non-normalized group-import fixture was syntax-checked separately |

No public production contract changed, so the conditional
`make test-module MODULE=<owner> INCLUDE_CONSUMERS=1` carrier was not
triggered. The changed Platform registry helper is architecture enforcement and
is covered by its unit and registry tests.

## Safety report

- Structural impact is limited to architecture enforcement: one exact Deptrac
  compatibility layer, one source-import guard, and literal `Modules/*/src/`
  discovery. There is no schema or data migration.
- Scoped tests cover the allowed and rejected paths, the registry repair, and
  table/FK ownership. Deptrac independently remains GREEN with no uncovered
  tokens.
- Rollback is the scoped P4.1 change set; no runtime data recovery is required.
  Remaining runtime/reflection and legacy-edge risks are recorded below.

## Open gaps and handoff

- P4.2 must prove the real TransferNotifier binding, school/actor scope,
  rollback absence, repeat handling, and the observable
  `contingent.transfer.completed` route effect.
- The 25 non-Platform legacy pairs are frozen, not presented as clean
  Contracts-only architecture. Their removal belongs to owning product slices;
  the guard prevents the debt from growing meanwhile.
- Historical migrations contain cross-module model references and FKs. P4.1
  proves the ownership rule for new writes but does not rewrite immutable DDL.
- Deptrac is GREEN and complete for analyzed source tokens; reflection/runtime
  registration not represented by static imports still needs the relevant
  provider/consumer behavior test.
