# P8.6 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=AiPersonalData"` | 5 passed (31 assertions) |
| `make test ARGS="--testsuite=Arch --filter=DataLifecycleCoverage"` | 4 passed (146 assertions) |
| `make test ARGS="--testsuite=Arch --filter=IsolationPerimeter"` | 3 passed |
| `make test ARGS="--testsuite=Arch --filter=Inv07TenancyAllowlist"` | 2 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.6 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | Arch DataLifecycleCoverage green for AI `#[PersonalData]` models | `DataLifecycleCoverageTest` — 4 passed |
| 2 | Dummy unregistered model fails erasure coverage | `DataLifecycleCoverageTest` — ErasureUnregisteredAiProfile |
| 3 | Erasure: 0 person-level rows except crisis retain | `AiPersonalDataLifecycleTest` — erases person-level ai rows |
| 4 | Consent revoke blocks future profile, keeps past | `AiPersonalDataLifecycleTest` — blocks new knowledge map rows |
| 5 | Cross-school read returns aggregate only | `AiPersonalDataLifecycleTest` — cross-school aggregate |
| 6 | Isolation perimeter linter green + deliberate violation red | `IsolationPerimeterTest` — 3 passed |
| 7 | `privacy.ai_task_retention_days = 0` rejected | `AiPersonalDataLifecycleTest` — rejects zero retention |

## Deliverables

- `idt_knowledge_map` migration + `KnowledgeMapEntry` model with `#[PersonalData]`
- `UpdateKnowledgeMap` / `ReadKnowledgeAggregate` — consent-gated writes, aggregate-only cross-school read
- `#[PersonalData]` on five AI carriers (`idt_knowledge_map`, `ai_recommendations`, `ai_lesson_summaries`, `ai_crisis_events`, `ai_task_payloads`)
- Retention policies: knowledge map, derived artifacts, task payloads (contour-split), crisis events
- `AiErasureHandler` contour `ai_personal` + `ConsentRevocationHandler` for `ai_behavior_analysis`
- Settings keys `privacy.ai_task_retention_days`, `privacy.ai_prescreen_retention_days` (min 1)
- `PerimeterModelList` + `IsolationPerimeterTest` (model-list, not prefix grep)
- `Inv07TenancyAllowlist` — `idt_knowledge_map`

## Known deviations

| Spec / canon | Executed |
|---|---|
| `bundles/P8.6.json` | Bundle carrier absent; inputs from `phases/P8/P8.6.md` |
| P8.5 prerequisite | Item executed out of plan order (P8.5 still ⬜); crisis retention reuses existing `privacy.crisis_event_retention_years` |
