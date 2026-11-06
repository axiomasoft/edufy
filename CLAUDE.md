<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit shared context in `.ai/guidelines/agent-entrypoint.md`, then run
  `bash scripts/build-agent-docs.sh`.
- The generator preserves native SwissKnifeMan/mAInd sections and other text after
  its end marker. `claude-hub.md` and `claude-memory.md` in `.ai/guidelines/` restore
  missing sections only; native owners maintain existing integration metadata.
- This is an apps-per-service monorepo (ADR-006). Keep domain work inside the owning
  `modules/<service>/<Module>/` package boundary and follow existing local patterns;
  each service has its own Laravel app; root `tests/` is a test-migration ledger
  source only (run tests through `tools/bin/test`).
- For active plan work, start at `plans/ACTIVE.md`, then read only that plan's
  status, handoff, contracts, and current phase.
- Product and technical context lives in `docs/`; use `docs/05_AI/_index.md`
  as the AI-context entrypoint.
- Preserve unrelated worktree changes and use scoped tests first. Run the broader
  `composer test` only when the affected behavior requires it.
- Follow `docs/03_Dev/Test_Strategy.md` and the active plan's validation map: choose
  module/scenario checks before running them, include affected consumers, and run
  full/image/release checks at their designated checkpoints, not after each task.
- For active execution, continue after each result: verify it, select the next authorized step, and act without waiting for another “continue”. A failed or blocked step calls for diagnosis, recovery, or independent work; recheck stale blockers. Report only key events. Stop only when the requested result is complete or no authorized meaningful work remains, and state the actual remaining blocker.
- Accept a relevant user answer or authorization as an instruction to resume the pending work; apply it and continue immediately without requesting another confirmation. Preserve valid completed provider answers and use supported recovery when a later transport failure occurs.
<!-- edufy:agent-entrypoint:end -->

<!-- swissknifeman:hub:start -->
<!-- swissknifeman hub: stub — skills and task-commands are connected natively; index and priority rules are not duplicated here. -->
<!-- swissknifeman:registry sha=695f52f0312f skills=209 -->
<!-- Full index: `skiller status` or generate-hub.sh --target <dir> --full-index. -->
<!-- swissknifeman:hub:end -->
<!-- maind:healthcheck hash=bef748bec91a (managed by maind — do not edit manually) -->
## mAInd — temporary project context and graph

Memory defaults to this project's private scope `project:edufy`. Read `ns:*` or `global`
only for an explicit cross-project request and when the scope is authorized.

Store only short useful temporary context: 48-hour default TTL, 72-hour maximum,
800 characters, at most 8 live entries per scope. Use one replaceable `active-handoff`
for continuity, then forget it when work finishes. Keep plans, decisions, progress,
commit history and durable rules in repository artifacts. Empty memory is normal.

Use `maind health --cwd` for connection symptoms or setup changes; repair with
`maind health --cwd --fix`. A memory outage does not block ordinary repository work.
Project connections: `maind graph --project edufy`.
<!-- /maind:healthcheck -->
