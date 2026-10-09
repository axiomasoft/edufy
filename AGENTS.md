<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit this context only in `.ai/guidelines/agent-entrypoint.md`, then run
  `bash scripts/build-agent-docs.sh`.
- This is an apps-per-service monorepo (ADR-006). Keep domain work inside the owning
  `modules/<service>/<Module>/` package boundary and follow existing local patterns;
  the root Laravel app was removed in A2.5; root `tests/` is a test-migration ledger
  source only (run tests through `tools/bin/test`).
- For active plan work, start at `plans/ACTIVE.md`, then read only that plan's
  status, handoff, contracts, and current phase.
- Product and technical context lives in `docs/`; use `docs/05_AI/_index.md`
  as the AI-context entrypoint.
- Preserve unrelated worktree changes and use scoped tests first. Run the broader
  `composer test` only when the affected behavior requires it.
