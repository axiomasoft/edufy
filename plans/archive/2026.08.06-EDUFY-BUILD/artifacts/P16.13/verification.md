# P16.13 verification

Type diagnostics on the current product went from 88 to 0. Commits `8b03bed` and `f00e566`. PHPStan still exits 1 because 37 dynamic table-ownership findings stay fail-closed. Those expressions are partition names, model-class purge targets, and other non-constant writes. The ownership rule was not weakened, and no baseline or suppression was added. Deptrac stays at 0 violations and 0 uncovered.

## Commands

| Command | Exit | Result |
|:--|--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Guard passed: `APP_ENV=testing`, database `edufy_test`, testing disk realpath `/var/www/html/storage/framework/testing`, no config cache. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Marketplace tests/Feature/Government` | 0 | 113 passed, 313 assertions, seed `1790146261`. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | Before: `file_errors` 125 (88 type + 37 `edufy.tableOwnership.dynamic`). After: `file_errors` 37, all `edufy.tableOwnership.dynamic`. Removed 88, added 0. Exit 1 is the remaining dynamic-ownership residue for P16.16, not a remaining type baseline. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 0 | Before (P16.12 after): 0 violations, 0 uncovered, allowed 6474. After: 0 violations, 0 uncovered, allowed 6481. |
| `vendor/bin/pint --test` on the changed working PHP paths | 0 | No remaining Pint diffs. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`. |
| `git diff --check` on the changed paths | 0 | No whitespace errors. |

## Type causes

State-machine closures pass an untyped `array` into methods that require `array<string, mixed>`. `MarketRow` normalizes that row at the call. Listing ids are read with `is_string` instead of a mixed cast. Decimal columns are checked with `DecimalString` before `bcmath`, so the original scale is preserved. Settings values and plucked identifiers are accepted only when they are strings. `isset` already excludes null, so the redundant null comparisons in `ListingPublicationGuard` were removed. `BelongsToSchool` / `PromotionFact` generics from package 2 are absent from this baseline.

## Pint evidence left untouched

The 2026-09-15 audit reported a global Pint failure of 63 files, including historical evidence PHP. This item formatted only the working PHP it changed. Two historical evidence files still fail Pint and were not edited:

| Path | SHA-256 | Diagnostic |
|:--|:--|:--|
| `plans/2026.08.06-EDUFY-BUILD/artifacts/P16.7/diagnostic-fixture/RecipientProbe.php` | `7f20668caffd5c5f6fa6597397c909568e15ae6bdacb53383dd597e1ab8a456f` | `class_definition`, `fully_qualified_strict_types`, `blank_line_after_opening_tag`, `braces_position`, `single_line_after_imports`, `single_line_empty_body`, `blank_line_after_namespace` |
| `plans/2026.08.06-EDUFY-BUILD/artifacts/P2.4-validation/api-check.php` | `e61f9500ce652bb4a70d3d5cab05f3c2e3291de3dd12e25e88746f22786d28c0` | `fully_qualified_strict_types`, `braces_position`, `statement_indentation`, `not_operator_with_successor_space`, `single_line_after_imports` |

They stay outside the product diff so the evidence bytes remain the recorded diagnostic. Pint config was not changed to hide them.

## Remainder

The 37 dynamic ownership rows stay red. Making those SQL targets literal would change partition and retention behavior, and accepting them in the rule would weaken P16.10. P16.16 accounts for that residue. Global analyser zero is not claimed.
