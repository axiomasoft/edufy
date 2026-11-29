# Evaluate AI behavior

Choose the observable result before selecting a test. Blocking a complete homework solution, recording a confirmed grade and delivering a crisis notification involve different owners and evidence. Run the examples from the repository root using the [development test harness](/development/).

## Check the tutor output guard

Run the focused AiCore integration cases. The service harness supplies the test application, capability configuration and isolated database. The cases call the service's `ai:eval:tutor` command and exercise its guard on stored outputs.

```sh
tools/bin/suite ai AiCore integration --filter='SocraticGateTest|Inv60Test'
```

The command reads `modules/ai/AiCore/resources/eval/tutor/*.json`. Each fixture supplies an `output` object and an expected Boolean `guard_hit`. The three checked-in cases cover a worked math answer, complete code and a completed essay. On success the command reports `{"suite":"tutor","fixtures":3,"passed":3}`. A mismatch or an empty fixture directory fails the evaluation.

The surrounding tests also inspect the prompt directive, the sanitized hint and the stored vision result. A negative case inserts an unguarded answer and verifies that the detector finds it. These results establish behavior for those fixed inputs. A measured rate of safe responses from a particular model requires sampled outputs from that model.

## Check an owner outcome

Use the command corresponding to the behavior under review. Each filter names an executable case in the owning module.

| Outcome under review | Focused command |
| --- | --- |
| A teacher's homework review changes the correct School record | `tools/bin/suite school Journal integration --filter='NativeHomeworkAcceptanceTest\|NativeHomeworkOwnerBoundaryTest'` |
| An AI proposal requires the initiator and current consent | `tools/bin/suite ai AiCore integration --filter=ProposalBoundaryTest` |
| Personal-data review and retention preserve the owner's obligations | `tools/bin/suite ai AiCore integration --filter='NativePersonalDataReviewTest\|NativeInteractiveRetentionTest'` |
| A learning aggregate binds to the material supplied by its owner | `tools/bin/suite ai AiCore integration --filter=NativeKnowledgeMapMaterialBindingTest` |
| A crisis notification reaches the native inbox and AI records the receipt | `tools/bin/suite ai AiCore integration --filter=CrisisContourTest` |
| A paid execution recovers its reservation after a lost acknowledgment | `tools/bin/suite ai AiCore integration --filter=RunLeaseRuntimeTest` |

## Interpret a result

Read the executed case names and counts in the suite report. For a cross-service claim, inspect the module's `tests/owner-boundaries.json` and the test setup. For example, `CrisisContourTest` requests Identity, School and Notifications runtime applications. The tutor guard uses fixed output fixtures. These setups answer different questions about the same student experience.

For a case inherited from the previous test layout, look up its original path in `architecture/ledger/test-migration.json`. Follow its disposition to the native successor or replacement check. The ledger records historical evidence and pending obligations. Re-run the relevant native suite to obtain a result for the current checkout.
