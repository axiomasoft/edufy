# Execution Handbook (Edufy Hybrid Monorepo)

Operational discipline aligned with FlexCRM's `plan/EXECUTION.md` and invariants **S00–S21**.

## §1. Scope Locking & Evidence Discipline (S00)

- Before editing, read `plans/ACTIVE.md` and the active plan's phase scope.
- Record concrete command outputs and exit codes as evidence before marking any phase or item complete.
- Never claim a gate passed without running it on the current working tree.
- Never revert, stage, or overwrite unrelated user changes or `.private/` dirty working trees.

## §2. Hard Block vs Evidence Debt

- **Hard block**: P0/P1 product defect, broken wire/schema contract (N−1 incompatible), unauthorized cross-service import, failing security invariant (`S01`–`S17`), or write-set collision. Stops merge/acceptance of the affected slice only.
- **Evidence debt**: unavailable external service, missing live container/registry credential, or pre-existing `.private/` pin drift outside task scope. Must be recorded explicitly with the exact reproducing command and never silently skipped or masked with green checks.

## §3. Checks & Gate Order

1. Fast structural checks: `php tools/bin/sync-cells --check`, `php tools/bin/workspace check`, `php tools/bin/contracts check`, `php tools/bin/naming-lint --strict`.
2. Clean Architecture & static analysis: `php tools/bin/workspace providers-check`, `php tools/bin/workspace deptrac-check`, `tools/vendor/bin/deptrac analyse --config-file=tools/deptrac/layers.yaml --no-cache`, `tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan-l9.neon`, `tools/vendor/bin/phpstan analyse -c tools/phpstan/phpstan.neon`.
3. Static arch self-audit & target architecture oracle: `php tools/tests/static-arch/run.php --self-audit`, `php tools/tests/target-architecture.php`.
4. Runtime/Docker checks: `php tools/bin/compose-prod --check`, `php tools/bin/compose-prod --check --files`, `php tools/bin/prod-doctor --strict-compose`.
5. Pre-push gate: `tools/bin/gate` (supports `--mode=local|pr-fast|pre-signoff|full|nightly` and `--receipt-out=<path>`).

## §4. Temporary Resource Cleanup

- Every executor must remove its task-owned temporary Docker projects, disposable test databases (`tools/bin/test-reaper --older-than=120m`), and expired state dirs (`tools/bin/prune-local-state`) before completing a task — including failed runs.
- Preserve active, shared, and other-project containers, volumes, networks, and worktrees.
- Keep live suite logs under `storage/hybrid/`.
- Confirm cleanup status and disk usage (`tools/bin/doctor disk`) in the final handoff.

## §5. Axioma Soft / Private Packages

- Reusable package changes belong in the owning repository checkout under `.private/` or `~/projects/packages/` — never commit vendored package copies or generated archives into Edufy.
- Verify pinned SHAs and lock freshness via `tools/bin/fetch-private --check` and `tools/bin/workspace check`.
- Load zero vendor migrations automatically (**S21**); own schema changes via explicit service migrations and `architecture/manifests/data-ownership.json`.

## §6. Worktree Hygiene

- Before launching parallel work, verify `git worktree list` and assign disjoint write sets.
- Never delete an active or dirty worktree owned by another task.
- Save receipts and commit SHAs before running `git worktree remove` and `git worktree prune`.
