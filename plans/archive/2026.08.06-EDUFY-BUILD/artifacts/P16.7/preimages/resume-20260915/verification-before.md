# P16.7 verification

- `docker compose exec -T app php scripts/run-test-artisan.php migrate`: 0; additive migrations applied.
- `migrate:rollback --step=1` then `migrate`: 0; parent-visibility columns roll back and reapply.
- `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Notifications tests/Feature/Journal/Marks`: 0; 24 passed, 117 assertions.
- Changed-path PHPStan: 0 file errors.
- Changed-path Pint: 0 files requiring changes.
- `git diff --check`: 0.
- `bash scripts/check-carry-forward.sh`: 0; historical canonical drift remains reported by its manifest, no files missing.

The full Pint invocation still reports the pre-existing `tests/Feature/Notifications/Invariants/Inv54CrisisFloorTest.php`; it is outside this item’s changed paths and is not suppressed.
