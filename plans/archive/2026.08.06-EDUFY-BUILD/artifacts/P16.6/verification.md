# P16.6 verification

## Baseline and reproduction

- Initial dirty worktree contained only `.claude/.maind-feature-log.last`; it was preserved and is not staged.
- Preimages of both detectors, the original dirty diff, HEAD and SHA-256 digests are in `preimages/`.
- `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` — exit 0. The guarded entrypoint enforced `APP_ENV=testing`, `edufy_test` and `storage/framework/testing`; no DDL was needed.
- Before the repair, the added historical-transfer scenario failed: an external outbound completed transfer was returned by `IncompleteTransferDetector` because `to_enrollment_id` was unconditionally required.

## Functional evidence

- `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Contingent/Invariants/TransitionDetectorsTest.php` — exit 0 after repair: 2 passed, 19 assertions.
- `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Contingent/Invariants Modules/Contingent/tests/Invariants` — exit 0: 18 passed, 53 assertions.
- The new regression covers external→school, school→external and A→B→C with no false findings. It also proves that a missing required recipient episode and an episode for another student remain findings. The detectors query only; no records are repaired.

## Diagnostics and integrity

- `vendor/bin/pint` on the three changed PHP paths, then `docker compose exec -T app vendor/bin/pint --test --format=json ...` — exit 0; `files: []`.
- `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` — exit 1, inherited global diagnostics: 1962 file errors. The changed detector paths retain only the existing module-registry ownership report for `idt_student_transfers`; no new closure/type diagnostic remains. That registry/enforcement debt belongs to P16.12.
- `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` — exit 1, inherited global result: 119 violations and 79 uncovered; no changed-path finding.
- `bash scripts/check-carry-forward.sh` — exit 0, no canonical file missing. `git diff --check` — exit 0.

## Delivered delta

Completed transfers are evaluated as historical endpoint facts. A platform donor is required only when `from_school_id` exists; a platform recipient only when `to_school_id` exists. Required episodes must match the transfer's school and student, and a required donor must be closed. A later transfer away from the recipient does not invalidate the completed earlier transfer.

Reused: `idt_student_transfers`, school-enrollment facts, the existing read-only detector command and invariant bootstrap. New: endpoint-sensitive joins and C08 regression coverage. No migration, suppression, allowlist, baseline or presentation/external-driver change was introduced.

## Commit

Scoped commit digest is recorded after the terminal plan closure.
