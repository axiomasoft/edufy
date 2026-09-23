# P8.1 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=AiCoreSchema"` | 10 passed (42 assertions) |
| `make test ARGS="--testsuite=Arch --filter=Inv07TenancyAllowlist"` | 2 passed |
| `make test ARGS="--testsuite=Arch --filter=TenantScopeCoverage"` | 1 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Schema acceptance (P8.1 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | Migrations apply on clean DB and rollback | `AiCoreSchemaTest` rollback/reapply |
| 2 | Partition on horizon after command; idempotent | `creates payload partitions through the horizon command idempotently` |
| 3 | Concurrent duplicate non-terminal subject rejected by DB | `rejects a second non-terminal ai_task for the same subject` |
| 4 | CHECK inv.78 rejects credits without account | `rejects ai_tasks rows that charge credits without a credit account` |
| 5 | `ai_tasks` has no `input`/`output` | table constraint test |
| 6 | Journal FKs + SET NULL on delete | `exposes journal ai_task foreign keys` + `keeps journal marks when an ai_task is deleted` |
| 7 | Inv07 allowlist | `Inv07TenancyAllowlistTest` — `ai_task_payloads` row; no `ai_task_slots` |
| 8 | `ai_crisis_events` deltas + review index; no `ai_session_id` | table constraint test |
| 9 | Tenancy isolation on school_id carriers | `isolates school-scoped AiCore rows` |

## P0 authority deviations (documented)

| P8.1 spec | Executed per P0.4/P0.5 |
|---|---|
| Partition `ai_tasks` | **Not partitioned** — incoming FKs; payload table partitioned instead |
| `ai_task_slots` | **Not created** — partial unique inv.40 on `ai_tasks` |
| `contour` / `AiTaskContour` | **Not created** — prescreen via `ai_tasks_prescreen_idx` |
| `unique(ai_task_id)` on payloads | `UNIQUE (ai_task_id, created_at)` — PG partition-key rule |
| Inv07 allowlist “two rows” | One P8.1 row (`ai_task_payloads`); plus `ai_agents`, `ai_crisis_events` as school-less carriers |

## Deliverables

- 8 migrations under `Modules/AiCore/database/migrations/`
- 7 enums (no `AiTaskContour`)
- 7 models + factories
- `EnsureTaskPartitions` + `ai:ensure-partitions` (daily schedule)
- `Inv07TenancyAllowlist` + `TenantSqlGuard` nullable-school paths for AiCore
