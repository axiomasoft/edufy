# P12.2 execution verification

**Item:** P12.2 — Регуляторные носители публикации: `age_rating` + `production_manifest` (W11-3)  
**Date:** 2026-09-19  
**Legal basis:** P0.13 verdict not loaded; implemented per `findings/P12-external-providers-legal-rag.md` §1/§2 (RAG 2026-08-07) and D144.

## Commands

| Command | Result |
|:--|:--|
| `make test ARGS="tests/Feature/ContentStudio/AgeClassificationTest.php"` | 5 passed |
| `make test ARGS="tests/Feature/ContentStudio/ProductionManifestTest.php"` | 3 passed |
| `php artisan migrate --pretend --force` | OK (additive `cnt_modules` columns + CHECK) |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `grep age_rating Modules/ContentStudio/src/Domain/Content/Models/CntCourse.php` | 0 matches |

## Scenarios (a–f)

| ID | Scenario | Test |
|:--|:--|:--|
| (a) | `age_rating` outside enum rejected by CHECK | `AgeClassificationTest` — rejects age_rating values outside the enum domain |
| (b) | `ClassifyModuleAge` without basis rejected | `AgeClassificationTest` — rejects classification without a non-empty basis |
| (c) | Re-classify before publish + audit; after publish forbidden | `AgeClassificationTest` — allows re-classification… / rejects classification after… |
| (d) | Manifest collects all models and human contributions | `ProductionManifestTest` — builds a manifest with every human contribution… |
| (e) | Manifest self-sufficient after `ai_tasks` removal | `ProductionManifestTest` — keeps manifest evidence after ai_tasks rows are removed |
| (f) | `CourseAgeRating::of()` MAX published only | `AgeClassificationTest` — derives course age rating as max over published modules only |

## Negative ritual

- Dropping `cnt_modules_age_rating_domain` causes scenario (a) to fail; restored before handoff.
- Removing `age_classifier` contribution assembly in `CollectModuleProductionSnapshot` causes scenario (d) to fail; restored before handoff.

## Completion notes

- **W11-3:** roadmap claimed regulatory fields existed in P7.5 DDL; they did not — fixed by additive carriers on `cnt_modules` (input for P0.15).
- Manifest write on `published` transition deferred to **P12.5** per item scope.

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P12.3
