# P10.5 — verification

**Date:** 2026-09-18  
**Item:** P10.5 — Кризис-контур на фактических источниках  
**Result:** GREEN

## Deliverables

| Artifact | Status |
|:--|:--|
| `Modules/Moderation/src/Application/Crisis/CrisisFork.php` | added |
| `Modules/Moderation/src/Application/Crisis/ManualCrisisEscalation.php` | added |
| `Modules/Moderation/src/Application/Crisis/CrisisSourceResolver.php` | added |
| `Modules/AiCore/src/Domain/Enums/CrisisSourceType.php` | added |
| `Modules/AiCore/src/Infrastructure/Crisis/CrisisAuditReader.php` | extended (basis + source_type in audit payload) |
| `Modules/AiCore/src/Policies/CrisisEventPolicy.php` | extended (factual source types) |
| `Modules/Moderation/src/Application/Prescreen/PrescreenAdapter.php` | wired CrisisFork before verdict return |
| `Modules/Moderation/src/Application/Processes/SanctionsProcessHandler.php` | wired ManualCrisisEscalation |
| `Modules/Moderation/src/Domain/Events/ModerationCrisisForkFailed.php` | added |
| `tests/Feature/Crisis/*` | 9 new tests |

## Validation

| Check | Result |
|:--|:--|
| `make test-preflight` | GREEN |
| `php artisan test --filter=Crisis` | 28/28 GREEN (9 P10.5 + 19 inherited AiCore/Notifications) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Evidence classes

- **real:** manual escalation via `ReportReason::Danger` and moderator `resolution=escalated` / `crisis=true`
- **synthetic (automatic):** prescreen fork with `labels[]` containing `crisis_risk` — agent `crisis` runs via `AgentRunner`, `confirm_required=false`

## Known deviations

- ModKit provider absent: automatic risk-tag path exercised via adapter + cached prescreen output in tests; production ModKit wiring remains dev-wave obligation (D124).
- `source_ref` DDL already present from P8.5 — no additive migration required.
