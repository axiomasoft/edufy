# P16.5 verification

## Environment and DDL

- `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` — exit 0; guarded entry point enforced `edufy_test`, `APP_ENV=testing` and isolated testing storage.
- `docker compose exec -T app php scripts/run-test-artisan.php migrate --force` → `migrate:rollback --step=1 --force` → `migrate --force` — all exit 0; additive migration `2026_09_15_110000_add_prescreen_content_to_idt_staff_verifications` rolls back and reapplies.

## Functional evidence

- Reproduction before repair: `DocumentAuthorizationTest --filter='authorizes_export'` failed twice at `ExportStudentFile`: the AzGuard catalog was built before dynamically registered panel builders and filtered out `app.contingent.documents.read`.
- Regression before repair: `SchoolContextTest --filter='resolves catalogued'` failed because the resolved permission set was empty.
- `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Contingent/Vetting tests/Feature/Contingent/Documents tests/Feature/Identity` — exit 0; **37 passed, 263 assertions**.
- The added scenarios prove: corrected documents and morph attachments replace prior material atomically; old case callbacks are rejected; only redacted `content_out` persists; mixed-case staff positions resolve equally in reader, policy and transfer audience; the all-schools expiry worker retries in the target school and clears tenant context on failure.

## Strict diagnostics

- `docker compose exec -T app vendor/bin/pint --test --format=json <all changed PHP paths>` — exit 0; `files: []`.
- `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` — exit 1 with the existing project-wide set reduced from 1970 to 1968 file errors. Normalized messages for every changed P16.5 path: `[]`; the two removed diagnostics were dynamic-table ownership reports from this migration.
- `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` — exit 1 with the existing global set: 119 violations, 79 uncovered. Normalized messages for every changed P16.5 path: `[]`.
- No suppressions, allowlist changes or baseline changes were made.

## Integrity and security review

- `bash scripts/check-carry-forward.sh` — exit 0; no canonical file missing.
- `git diff --check` — exit 0.
- Focused auth/tenant review of changed scope found no unsafe raw query, request mass assignment, serialization, XSS or CSRF surface. The sole `forceFill` writes server-controlled staff liveness fields.

## Commit

- One scoped commit: `fix(contingent): repair vetting resubmission and role resolution`. Its immutable Git digest is reported by the terminal delivery receipt after this artifact is committed.

## Delivered owner delta

- `resubmit` replaces only supplied application material and attachments, clears `request_id`, `case_id` and prior redacted result atomically, and re-enters prescreen.
- `PrescreenPort` documents optional frozen `content_out`; only the sanitised result is saved in additive `prescreen_content`.
- Identity normalizes membership positions once; catalogued semantic permissions drive vetting review and transfer audience. `secretary` has only the pre-existing transfer manage/notify surface; no wildcard is introduced.
- The existing hold-expiry command is scheduled through a bounded active-school loop, with an explicit school ID and three local retries.
