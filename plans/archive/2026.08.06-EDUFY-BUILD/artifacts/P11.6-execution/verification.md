# P11.6 execution verification

**Item:** P11.6 — Инварианты W10, retention/erasure, demo corpus, acceptance detector  
**Date:** 2026-09-19  

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="--testsuite=Feature --group=KnowledgeBaseInvariants"` | 21 passed (46 assertions) |
| `make test ARGS="tests/Feature/ContentStudio/KbLifecycleTest.php"` | 3 passed |
| `make test ARGS="tests/Feature/ContentStudio/KbDemoCorpusTest.php"` | 1 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Invariant coverage

| Number | Status |
|:--|:--|
| 59, 61, 62, 7, 77, 80 | GREEN — detector + negative ritual |
| 60 | **Not closed** — P14 / D141 (tutor level-2) |

## Deliverables

- `DataLifecycleRegistry` handlers for `kb_` contour (D140)
- `KbDemoCorpusSeeder` through publication FSM
- `CatalogueAcceptanceCheck` — 0 published without approved legal status

## Next

**Next:** run-items: task:plan-close 2026.08.06-EDUFY-BUILD P11
