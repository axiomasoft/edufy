# P8.4 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=HomeworkCheck"` | 10 passed (32 assertions) |
| `make test ARGS="--testsuite=Arch --filter=AiCoreForeign"` | 1 passed |
| `make test ARGS="--testsuite=Feature --filter=HomeworkWorkflow"` | 14 passed (30 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.4 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | End-to-end path creates one `ai_confirmed` mark and closes submission | `HomeworkCheckE2eTest` — `creates one ai_confirmed mark and returns submission` |
| 2 | Failed INSERT rolls back task confirmation | `rolls back task confirmation when ai_confirmed mark insert fails` |
| 3 | Teacher override changes `jrn_marks.value`, `ai_tasks.output` unchanged | `keeps ai_tasks.output unchanged when teacher overrides value` |
| 4 | `rejected` creates no mark, `rejected_reason` filled | `rejects AI without creating a mark` |
| 5 | Modes `off`/`on_teacher_request`/`auto_on_submit` per P4.5 degradation | `respects homework_check_mode degradation` (×3) |
| 6 | Double request → one `task_id` | `returns the same active task on duplicate request` |
| 7 | `ai_confirmed` refused without attested task | `refuses ai_confirmed marks when the ai task is not attested` |
| 8 | Arch: AiCore — 0 foreign model imports | `AiCoreForeignModelsTest` |
| 9 | Cancel active run on submission (inv 44) | `cancels an active AI run for a submission` |

## Known deviations

| Spec / canon | Executed |
|---|---|
| `bundles/P8.4.json` | Bundle carrier absent; inputs from `phases/P8/P8.4.md` |
| `RequestAiCheckOnSubmission` listener | Inline call in `SubmitAction` retained (no duplicate listener) |

## Deliverables

- `HomeworkCheckAgent` + prompt contract (`Infrastructure/Agents/`)
- `AiCheckPortAdapter` closes P4.5 port → `AgentRunner`
- `ConfirmAiCheckAction` / `RejectAiCheckAction` — inverted write (D98), atomic mark + task confirm
- `CancelAiCheckForSubmissionAction` — inv 44
- `AgentTaskReader` / `AgentRunCancellation` contracts
- `MarkWriter::recordAiConfirmed()` — inv 20 enforcement before INSERT
- `AiConfirmedMarkDetector` — real `ai_tasks` attestation join
- `tests/Feature/AiCore/HomeworkCheck/HomeworkCheckE2eTest.php`
- `tests/Arch/AiCoreForeignModelsTest.php`
