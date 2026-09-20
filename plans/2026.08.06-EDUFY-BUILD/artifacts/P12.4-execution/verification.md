# P12.4 execution verification

**Item:** P12.4 — FSM `cnt_modules`, batch pipeline via `AgentRunner`, template rotation, job retry, credit gate  
**Date:** 2026-09-19

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/ContentStudio/ContentPipelineTest.php"` | 4 passed |
| `make test ARGS="tests/Feature/ContentStudio/TemplateRotationTest.php"` | 3 passed |
| `make test ARGS="tests/Feature/ContentStudio/GenerationRetryTest.php"` | 3 passed |
| `make test ARGS="tests/Feature/ContentStudio/ProductionCreditsTest.php"` | 1 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Scenarios (plan acceptance)

| ID | Scenario | Test |
|:--|:--|:--|
| (a) | Legal FSM walk + blocked shortcuts | `ContentPipelineTest` — walks every legal module edge…; rejects illegal shortcuts… |
| (b) | Direct `UPDATE status` forbidden | `ContentPipelineTest` — blocks direct status updates… |
| (c) | Rotation N=5, six templates | `TemplateRotationTest` — excludes the last five templates on the sixth run… |
| (d) | Window collapse (3 templates, N=5) | `TemplateRotationTest` — collapses the rotation window… |
| (e) | Deterministic seed | `TemplateRotationTest` — picks the same template for the same deterministic seed |
| (f) | Retry = new row + new `ai_task_id`, old → `retrying` | `GenerationRetryTest` — creates a new job row with attempt 2… |
| (g) | Max attempts → `failed` + `studio.job.failed` | `GenerationRetryTest` — marks the job failed and emits… |
| (h) | No job without style profile (inv 65) | `GenerationRetryTest` — does not start a job when style profile is unavailable |
| (i) | Credit denial → `storyboarded` + `studio.production.blocked_by_credits` | `ProductionCreditsTest` — keeps the module storyboarded and emits… |

## Completion notes

- Domain events use registry prefix **`studio.*`** (`module_short: studio`), not literal `content.*` in plan prose.
- `module.publish` guard remains **false** until **P12.5**.
- `ResolveSubjectScope`: whitelist for `vid_scenes` / `cnt_modules` (no course/kb lookup path).
- `consistency_check` / `assembly` jobs persist with `provider_adapter = aicore_agent` (no external video/TTS provider).
- AiCore `events-registry.json`: `agent_code` enum extended for five content agents on task lifecycle events.

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P12.5
