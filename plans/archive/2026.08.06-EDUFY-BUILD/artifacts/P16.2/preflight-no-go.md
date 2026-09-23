# P16.2 preflight — NO-GO

Run: 2026-09-15 · command: `task:plan-run 2026.08.06-EDUFY-BUILD P16.2`.

## Completed read-only checks

- Current Codex route is attested as `gpt-5.6-terra/high` (`implementation/high`), matching P16.2 routing.
- The five required Layout v2 carriers were captured as one immutable snapshot: `26f44dc85a11e0593fd95f5b7bf331b3aa14f501f91d4950c84e1d3733ddd2d1`.
- Docker services are healthy. Direct Artisan preflight confirms `APP_ENV=testing`; `migrate:status --env=testing` resolves the isolated test database. The literal command in the item (`scripts/test-artisan.php migrate:status`) is not a valid Artisan preflight because that wrapper invokes `artisan test`; the safe `scripts/run-test-artisan.php` exists for DDL commands.
- Focused baseline `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Timetable` is red: 41 passed, 1 failed, 92 assertions. The reproduced failure is `tests/Feature/Timetable/Invariants/LessonChangeOverlapTest.php:43`: the expected `ValidationException` is not thrown.

## Blocking execution gate

`task.plan_evidence.compile_graph(..., execution_ref='HEAD')` returns:

```text
EXECUTION_INPUTS_NOT_ANCESTOR: нет committed input
plans/2026.08.06-EDUFY-BUILD/bundles/P16.2.json
```

The selected item specification, bundle, and its required inputs are all untracked at
`HEAD` (`f4cef59871c3f2fc560e3d9a251c19a1d6a19a0c`). The protocol requires portable
execution inputs to be committed or produced by a completed predecessor before product
work or a start journal event. This cannot be repaired in the P16.2 code slice without
staging and committing pre-existing plan/design files owned by the current dirty worktree.

## Runnable repair

Commit the P16 plan carriers and declared inputs as their own plan/design change, preserving
unrelated worktree changes. Then rerun P16.2 from its fresh committed snapshot. No P16.2
product code, generated state, or journal entry was changed in this attempt.
