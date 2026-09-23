# P16.1 verification

Run: 2026-09-15 · attempt 1 · route `gpt-5.6-terra/high`.

## Acceptance evidence

| Check | Result |
| --- | --- |
| Focused baseline: `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Journal/TermMark tests/Feature/Journal/Marks` | green — 15 passed, 88 assertions |
| Migration apply / rollback / reapply on the isolated `edufy_test` database | green — both `2026_09_15_090000_add_final_mark_year_context` and `2026_09_15_090010_add_homework_term_context` rolled back and reapplied |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Journal tests/Feature/Contingent/Transitions/PromotionRegressionTest.php` | green — 138 passed, 528 assertions |
| PHP syntax checks for added PHP files | green |
| `docker compose exec -T app vendor/bin/pint --test --format=json …` on changed P16.1 PHP files | green — exit 0 |
| `bash scripts/check-carry-forward.sh` | green — no canonical file missing |
| `git diff --check` | green |

## Implemented acceptance boundary

- SchoolOrg resolves the unique active period by school, academic year, grade and date; zero or multiple matches are a domain error.
- Homework carries its resolved term from issue through submission and review/return, including a safe one-time materialization for legacy rows.
- Term finalization accepts an explicit authorized subject set and validates the full set before any write. Retake-rule names are checked before cardinality branching.
- Typed year/exam finalization records `academic_year_id`; PostgreSQL now separates term roots from year/exam roots and preserves correction chains.
- `journal.final_mark.finalized` has a registry-declared typed payload.

## Strict global diagnostics

| Check | Result | Classification |
| --- | --- | --- |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | red — 1,889 file errors | repository-wide baseline; no pre-run global PHPStan snapshot was available, so no delta is claimed. Global zero is owned by P16.12/P16.13/P16.16. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | red — 117 violations, 80 uncovered | repository-wide baseline; P16.1 does not close the global architecture backlog. |

## Worktree / commit

No commit was created. The worktree already contained extensive unrelated owner changes, including overlapping Journal/Homework files; staging a single commit would have risked capturing them. P16.1 changes remain unstaged for owner review and selective commit.
