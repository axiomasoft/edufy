# P11.5 execution verification

**Item:** P11.5 — Профиль обучения, `PretrainingGate`, периметр 77/80  
**Date:** 2026-09-19  

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/ContentStudio/PretrainingGateTest.php"` | 6 passed (8 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

- `idt_knowledge_map.kb_topic_id` FK (D137, AiCore migration)
- `TopicResolutionPort` / `PretrainingGate` + `kb.pretraining_gate_enabled` (D138)
- Perimeter list extended for kb models (inv 80)

## Known deviations

| Topic | Note |
|:--|:--|
| D138 | Journal homework flow does not call `PretrainingGate` yet — handoff to P0.15 / lesson wave |
| Inv 77 | Cross-school aggregate-only — tested via resolver/invariant layer |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P11.6
