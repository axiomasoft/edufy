# P10.6 — verification

**Date:** 2026-09-18  
**Item:** P10.6 — Витрина `pub_`: сайт и страницы, фазы заявки FSM-01, write-фасад `Showcase\Contracts`  
**Result:** GREEN

## Deliverables

| Artifact | Status |
|:--|:--|
| `Modules/Showcase/src/Contracts/ShowcaseWriter.php` | added |
| `Modules/Showcase/src/Application/ShowcaseWriter.php` | added |
| `Modules/Showcase/src/Application/ShowcaseWriteGuard.php` | added |
| `Modules/Showcase/src/Application/Sites/*` | added |
| `Modules/Showcase/src/Application/Pages/*` | added |
| `Modules/Showcase/src/Application/Enrollment/*` (6 FSM edges + activate) | added |
| `Modules/Showcase/src/Application/News/PublicNewsReader.php` | added |
| `Modules/Showcase/src/Domain/Fsm/EnrollmentRequestMachine.php` | added |
| `Modules/Showcase/src/Domain/Events/*` | added |
| `Modules/Showcase/src/Http/Controllers/PublicSiteController.php` | added |
| `tests/Feature/Showcase/*` | 3 test files, 20 cases |
| `deptrac.yaml` — Showcase → ContingentContracts | updated |
| `docs/03_Dev/design/19_MODULE_MAP.md` — Showcase → Contingent | updated |

## Validation

| Check | Result |
|:--|:--|
| `php scripts/test-artisan.php --testsuite=Feature --filter=Showcase` | 20/20 GREEN (33 assertions) |
| Arch: enrollment request single write path | 1/1 GREEN |
| `grep idt_school_enrollments Modules/Showcase/src` | 0 matches |
| `bash scripts/check-carry-forward.sh` | GREEN |

## FSM-01 coverage (this phase)

| Edge | Status |
|:--|:--|
| `enrollment.request` | implemented |
| `enrollment.register` | implemented |
| `enrollment.take_in_review` | implemented |
| `enrollment.approve` | implemented (guard: `child_grade`) |
| `enrollment.reject` | implemented |
| `enrollment.cancel` | implemented |
| `enrollment.activate` | **P2.5** — consumed via `EnrollmentService::activate()` from `ActivateRequest` |

## AC mapping

| AC | Owner | Note |
|:--|:--|:--|
| AC-1 happy-path (approve + activate) | P10.6 + P2.5 | tested via activate mock + walk-in sequence |
| AC-2 multi-school | P2.5 | activate guard per (student, school) |
| AC-3 duplicate activate guard | P2.5 | inv. 92 on Contingent side |
| AC-4 cross-school policy | P10.6 | staff policy via `SchoolMembershipReader` |
| AC-5 re-enrollment | P2.5 | `entry_basis` in `ActivateEnrollment` |

## Known deviations

- `entry_order_id` FK to `idt_enrollment_orders` deferred to P6.2 — activate passes `null` (same as P2.5 guard).
- Public news hydration requires `social.driver=fake` in tests; production SocKit driver remains release-gate (P10.3).
