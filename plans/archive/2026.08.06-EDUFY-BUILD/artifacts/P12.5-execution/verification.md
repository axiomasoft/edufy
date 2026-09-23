# P12.5 execution verification

**Item:** P12.5 — Module publication: four guards, manifest snapshot, CHECK, inv 45  
**Date:** 2026-09-19

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/ContentStudio/ModulePublicationTest.php"` | 9 passed |
| `make test ARGS="tests/Feature/ContentStudio/PublicationGatesTest.php"` | 4 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `php artisan migrate --pretend` | valid (publication CHECK migration) |

## Scenarios (plan acceptance)

| ID | Scenario | Test |
|:--|:--|:--|
| (a) | Legal gate rejection via P11.3 `LegalPublicationGate` | `ModulePublicationTest` — rejects publication when the P11.3 legal gate…; stub gate proves injection |
| (b) | QA `approved` required (application guard) | `ModulePublicationTest` — rejects publication without an approved QA review… |
| (c) | Age block required on guard + DB | `ModulePublicationTest` — rejects publication without age classification… |
| (d) | Manifest + status atomic (rollback) | `ModulePublicationTest` — rolls back publication when the transaction fails… |
| (e) | Manifest immutable after publish | `ModulePublicationTest` — blocks rewriting the manifest after publication |
| (f) | Direct `UPDATE status='published'` blocked | `ModulePublicationTest` — blocks direct status updates… |
| (g) | inv 45 `n/a` platform / holder denied | `PublicationGatesTest` — platform n/a line + school holder without entitlement |
| (z) | Guard order: legal before QA | `PublicationGatesTest` — prefers the legal gate failure reason… |

## Detector queries

After happy-path publish in tests:

- `published` without approved QA → **0**
- `published` without age/manifest → **0**

## Completion notes

- Single publish path: `PublishModule` → `module.publish` with guards (legal → QA → age → entitlement) and manifest captured in the same FSM transaction.
- CHECK `cnt_modules_published_publication_check` is the second rubric for age + manifest only (QA remains application guard + detector query).
- Domain event: `studio.module.published` (registry prefix `studio.*`).

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P12.6
