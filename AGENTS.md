<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit shared context in `.ai/guidelines/agent-entrypoint.md`, then run
  `bash scripts/build-agent-docs.sh` (preserves native sections after end marker).
- Apps-per-service monorepo (ADR-006/007/008): 14 services in `apps/<service>/`
  (12 owner cells + `admin`/`student` BFFs) and 21 domain modules in
  `modules/<service>/<Module>/`; each service has its own Laravel app; root
  `tests/` is a test-migration ledger source only (run tests through `tools/bin/test`
  or `tools/bin/suite`).
- Keep domain work inside the owning `modules/<service>/<Module>/` boundary and
  wire contracts in `contracts/<owner>/`. Start module work with
  `php tools/bin/context-pack <Module>` (reads `CONTEXT.md` and writes `.context/<Module>/`).
- Core CLI tools (no root `composer test` or root `artisan`):
  - Scoped module tests: `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`
  - Batch module tuples: `tools/bin/suite --batch <tuples.json>`
  - Direct/service runner: `php tools/bin/test module <Module> --suite <unit|application|integration>`
  - Architecture & manifests: `php tools/bin/workspace check` (`manifest --write` after contract changes)
  - Contracts & gates: `php tools/bin/contracts check`, `tools/bin/isolation`, `tools/bin/gate`
- Preserve unrelated worktree changes and use scoped tests first. Follow
  `docs/development/testing/suites.md`: include affected consumers and run full/image/release
  gates at designated checkpoints. Write live suite logs outside package trees
  (e.g. `storage/hybrid/`).
- For active plan work, start at `plans/ACTIVE.md` (local/gitignored; all core
  architecture programs are completed). Product and AI context lives in `docs/`;
  use `docs/ai/index.md` as the AI-context entrypoint.
- Continue active work after each result without waiting for “continue”: verify,
  diagnose failures, and take the next authorized step. Apply user authorizations
  immediately.
<!-- edufy:agent-entrypoint:end -->
