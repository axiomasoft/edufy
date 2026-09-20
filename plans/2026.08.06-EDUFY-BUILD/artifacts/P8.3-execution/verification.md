# P8.3 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `php scripts/test-artisan.php tests/Feature/AiCore/Lifecycle/` | 26 passed (59 assertions) |
| `php scripts/test-artisan.php tests/Arch/AiCoreLlmBoundaryTest.php` | 1 passed (1 assertion) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.3 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | 12 legal FSM edges pass; 3 illegal transitions rejected | `AiTaskFsmTest` — legal edges by name; `rejects awaiting_confirmation to completed bypassing confirmed`, `rejects crisis agent transition to awaiting_confirmation`, `rejects failed to running` |
| 2 | Direct `UPDATE` of `ai_tasks.status` blocked outside FSM | `AiTaskWriteGuardTest` — eloquent + query builder |
| 3 | Repeat run on active subject returns same `task_id` | `returns the same task_id when rerunning on an active subject` |
| 4 | Terminal transition rollback leaves active slot intact | `rolls back a terminal transition and keeps the active subject slot intact` |
| 5 | Sweep: stale `running` → `failed(timeout)`; `awaiting_confirmation` untouched; re-sweep no-op | `SweepStaleRunsTest` |
| 6 | `CreditGate` called on create; `unpriced` → `credits_cost = 0` + audit | `calls CreditGate once per create and stores unpriced runs with zero cost` |
| 7 | Metering fills `model`/`tokens_in`/`tokens_out`/`latency_ms` | `records metering fields from the LLM result` |
| 8 | No LLM SDK imports outside `Infrastructure/Llm` | `AiCoreLlmBoundaryTest` |
| 9 | Domain events published in outbox with transitions | `AiTaskOutboxTest` — `aicore.task.awaiting_confirmation`, `completed`, `failed` |

## Known deviations

| Spec / canon | Executed |
|---|---|
| Event names `ai.task.*` (DP-06 prose) | Registry/events use `aicore.task.*` (platform envelope convention) |
| `ai_task_slots` table (D94) | P8.1 deviation retained: partial unique on `ai_tasks` is the slot carrier |
| `failed` payload free-text `error` | Outbox registry uses `failure_kind` enum (`timeout`/`provider`/`configuration`/`unknown`) |
| `bundles/P8.3.json` | Bundle carrier not generated in tree; inputs read from `phases/P8/P8.3.md` + findings |
| Cross-module subject scope | Caller supplies validated `school_id`/`student_id`; AiCore resolves owned `ai_*` tables only |
| `NamedStateMachine` nested fires | `transactional()` reuses outer TX; `Application\\Run\\*` allowed as composition orchestrators |
| `AiTaskMachine` writer resolution | Lazy `app(AiTaskRunWriter::class)` per edge (not cached at boot) |

## Deliverables

- FSM `ai_tasks` on `StateMachinePort` — 12 edges (`task.create` + 11 transitions)
- `AgentRunner` / `TaskConfirmation` contracts + run actions
- `LlmPort` + `FakeLlmDriver` + `LlmDriverManager` (config deny without driver)
- `MeteringPort` + `TaskFieldsMetering`
- `CreditGate` + `UnpricedCreditGate`
- Sweep `ai:tasks:sweep` + `SweepStaleRunsJob`
- Domain events + `Modules/AiCore/resources/events-registry.json`
- `tests/Feature/AiCore/Lifecycle/**` + `tests/Arch/AiCoreLlmBoundaryTest.php`
