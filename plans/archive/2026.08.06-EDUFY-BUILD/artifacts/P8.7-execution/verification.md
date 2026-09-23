# P8.7 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=AiCoreInvariants"` | 39 passed (71 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.7 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | Inv 1/5: detector + negative ritual (ai_confirmed without attested task) | `Inv01_05_AiCannotWriteMarksTest` + `Journal\Domain\Detectors\AiConfirmedMarkDetector` |
| 2 | Inv 20: atomic homework pair detector + rollback ritual | `Inv20_AtomicHomeworkMarkTest` + `AtomicHomeworkMarkDetector` |
| 3 | Inv 39: crisis cannot await_confirmation; crisis notification detector | `Inv39_CrisisFailOpenTest` + FSM topology |
| 4 | Inv 40: single active run via partial unique index | `Inv40_SingleActiveRunTest` + `DuplicateActiveSubjectDetector` |
| 5 | Inv 41/42: domain attestation + partial consume ledger | `Inv41_42_ConsumeAndAtomicityTest` |
| 6 | Inv 43: sweep never touches awaiting_confirmation (30d) | `Inv43_SweepNoTtlTest` + `AwaitingConfirmationSweepViolationDetector` |
| 7 | Inv 44: withdrawn subject leaves no active runs | `Inv44_SubjectWithdrawalTest` + `WithdrawnSubjectActiveRunDetector` |
| 8 | Inv 45: published artifacts entitlement detector | `Inv45_EntitlementOnPublishTest` |
| 9 | Inv 46/48/78: paying-context CHECK + gate contract | `Inv46_48_CreditGateContractTest` + `CreditAccountXorViolationDetector` |
| 10 | Inv 77/78: aggregate-only knowledge read + XOR schema | `Inv77_78_PayingContextAndAggregateTest` |
| 11 | Inv 80: perimeter linter | `Inv80_PerimeterTest` + `IsolationPerimeterTest` pattern |
| 12 | D94: active-subject slot equivalence (no `ai_task_slots`) | `SlotEquivalenceTest` + `ActiveSlotEquivalenceDetector` |
| 13 | D53: AiCore personal-data lifecycle registry | `LifecycleRegistryCoverageTest` |

## Deliverables

- 11 detectors in `Modules/AiCore/src/Infrastructure/Detectors/` (+ `AiTaskDetectorSupport`)
- 13 invariant test files under `tests/Feature/AiCore/Invariants/`
- `RunAiDetectorsCommand` (`ai:detectors`)
- `TenantSqlGuard` allowlist for detector reads (platform context)
- `aiRunDetector()` helper in lifecycle support

## Known deviations

| Spec / canon | Executed |
|---|---|
| `bundles/P8.7.json` | Bundle carrier absent; inputs from `phases/P8/P8.7.md` |
| `ai_task_slots` (D94) | P8.1 deviation retained: slot equivalence via `ai_tasks_active_subject_uniq` on `ai_tasks` |
| Inv 41 / 46 / 48 / 45 | Partial until P9 — tests named «частично: денежное плечо — P9»; no `credit_entry_id` column (F-72); `UnpricedCreditGate` stub |

## Pending Work (P9)

- Full `consume` ledger and `CreditGate` implementation (inv 41, 46, 48)
- Publish-time `EntitlementPort` with billing grants (inv 45)
