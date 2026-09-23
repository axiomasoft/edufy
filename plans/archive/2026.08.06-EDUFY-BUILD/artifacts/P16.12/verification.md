# P16.12 verification

A01 owner writes now sit in the module that owns the table. The ten historical TenantBypass calls and the two NoImplicitSchoolResolution calls are already absent from `Modules/**/src`. Deptrac strict stays at 0 violations and 0 uncovered. PHPStan foreign table writes went from 125 to 0. Thirty-seven unproved dynamic table names and 88 pre-existing non-ownership diagnostics stay red for P16.13 and P16.16. Rules, allowlists, suppressions, and baselines were not weakened.

## Commands

| Command | Exit | Result |
|:--|--:|:--|
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Guard passed: `APP_ENV=testing`, database name ends with `_test`, testing disk, no config cache. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Arch/TenantBypassTest.php tests/Arch/NoImplicitSchoolResolutionTest.php` | 0 | 2 passed, 2 assertions, seed `1790142870`. Reproduced before the repair; both were already green. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Unit/Arch tests/Arch/TenantBypassTest.php tests/Arch/NoImplicitSchoolResolutionTest.php Modules/Contingent/tests/Feature/Enrollment Modules/Contingent/tests/Invariants Modules/Clubs/tests/Invariants Modules/Identity/tests/Feature/Consents/AppendOnlyConsentServiceTest.php Modules/Identity/tests/Feature/Onboarding/SettingsSchoolOnboardingServiceTest.php` | 0 | 87 passed, 432 assertions, seed `1790143721`. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | Before: `file_errors` 250, ownership 125 foreign + 37 dynamic. After: `file_errors` 125, ownership 0 foreign + 37 dynamic, 88 other. Exit 1 is the remaining project baseline, not a green PHPStan run. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 0 | Before and after: 0 violations, 0 uncovered. After allowed 6474. |
| `vendor/bin/pint --test` on the changed PHP paths | 0 | No remaining Pint diffs. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`. |
| `git diff --check` on the changed paths | 0 | No whitespace errors. |

## What moved

Foreign `Schema`/`DB` writes moved into the owning module without rewriting applied SQL: journal AI-task foreign keys, billing credit foreign keys on `ai_tasks`, ministry id on `org_schools`, region scope level, grade-scale foreign key on `idt_class_subjects`, and the marketplace reportable-type row. Defensive `down()` statements that dropped a constraint on another module's table were removed where a later owner migration already drops that constraint or its table.

Runtime writes call the owner: staff membership updates go through `PlatformBanStaffMembership`, pending buyer payments through `RegisterPayment`, erasure tombstones and anonymized actors through `UserRecordWriter`, held-message reports through `HeldMessageReportWriter`, and school-org scope activation through `SetScopeLevelsSeeder`. Test and seeder factories call `UserRecords`, `OrgRecords`, `SiteRecords`, and `BillingRecords`, so the `create` expression lives in the owner module.

## Map

`password_reset_tokens`, `sessions`, `soc_polls`, `soc_poll_votes`, `ai_cross_border_recipients`, `ai_cross_border_notifications`, and `ai_primary_collections` are exact owners of the modules that already have the models and the create migrations. `idt_knowledge_map` is owned by AiCore: the perimeter model, retention, and writes already live there, and Tutoring cannot call that model without a new Deptrac edge. Tutoring lists the table in `not_owned`. This is a registry assignment, not an allowlist exclusion.

## Remainder

The original 117 Deptrac violations and 80 uncovered files are not in the current tree. The 37 dynamic ownership rows stay fail-closed: the table expression is not a proved constant. The 88 other PHPStan messages are the previous type baseline. Neither is suppressed. Global analyser zero remains P16.13 and P16.16.

`Modules/Marketplace/src/Domain/Lifecycle/PurchaseLifecycleHandler.php` is still an untracked foreign file. Its tombstone write now calls `UserRecordWriter` in the worktree and was not added to this commit.
