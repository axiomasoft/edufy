# P16.10 verification

The ownership rule now reads one resolver over the module-map JSON: exact `owns_tables`, `owns_prefixes`, `not_owned`, alias stripping, and fail-closed ambiguity. PHPStan constant strings and a bounded proof of `Model::getTable()`, local assignments, and migration helpers distinguish a proved table name from an unknown one. Only writes are checked: Eloquent, query-builder, statement SQL, and schema DDL, including module tests outside `src`. Reads of another module's table are not writes. Foreign writes stay red.

## Commands

| Command | Exit | Result |
|:--|--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Guard passed: `APP_ENV=testing`, database name ends with `_test`, testing disk, no config cache. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Unit/Arch` | 0 | 27 passed, 195 assertions, seed `1790138327`. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | Before the rule change: `file_errors` 90, ownership 1 foreign + 1 dynamic (both reads). After: `file_errors` 250, ownership 125 foreign + 37 dynamic. PromotionFact has no ownership row. Exit 1 is the remaining project baseline, not a green PHPStan run. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 0 | 0 violations, 0 uncovered, 6486 allowed. |
| `docker compose exec -T app vendor/bin/pint --test --format=json` on the changed PHP paths | 0 | No remaining Pint diffs. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`. |
| `git diff --check` on the changed paths | 0 | No whitespace errors. |

## Ownership delta

The two package-2 PromotionFact diagnostics were constant `(new PromotionFact)->getTable()` calls. They are absent from `phpstan-after.json`.

The 37 remaining dynamic rows are unproved names: a foreach variable, a `class-string` purge, or SQL whose table expression is not a constant. They stay fail-closed. The 125 foreign rows are writes whose target is another module or has no registry owner, including the historical parent-link, consent, `idt_class_subjects`, and Identity test `org_schools` writes. Rules, allowlists, suppressions, and baselines were not weakened.

Classification of the previous 131 messages, plus the two PromotionFact rows: `ownership-classification.md`.
