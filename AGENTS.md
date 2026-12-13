<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit .ai/guidelines/agent-entrypoint.md, then run `bash scripts/build-agent-docs.sh` at the
  generation checkpoint. It preserves native sections after the end marker.
- Apps-per-service (ADR-006/007/008): Laravel services in `apps/<service>/`,
  domain modules in `modules/<service>/<Module>/`, wire contracts in
  `contracts/<owner>/`. Keep domain work inside the owning module.
- Context: L0 is this guide. L1: `php tools/bin/ctx locate <term>`.
  L2: `php tools/bin/ctx slice <op|Module>` or
  `php tools/bin/context-pack <Module> --compact`. L3: read the relevant
  files and lines from `files_to_read_l3`. The full `php tools/bin/context-pack <Module>`
  reads `CONTEXT.md` and writes `.context/<Module>/`.
- Scoped tests: `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`.
  Batch: `tools/bin/suite --batch <tuples.json>`.
  Direct: `php tools/bin/test module <Module> --suite <unit|application|integration>`.
  Run Laravel commands from the service app. Root `tests/` is a migration ledger.
- Checks: `php tools/bin/workspace check`, `php tools/bin/contracts check`,
  `tools/bin/isolation`, `tools/bin/gate`. Regenerate manifests at the
  designated checkpoint with `php tools/bin/workspace manifest --write`.
- Preserve unrelated changes. Start with scoped tests for affected owners and
  consumers. Follow `docs/development/testing/suites.md` for full, image and
  release gates. Keep live suite logs under `storage/hybrid/`.
- Read `plans/ACTIVE.md` for the active plan. Keep plans in the repository under `plans/`.
  Start AI and product context from `docs/ai/index.md`.
- Continue authorized work through validation. Diagnose failures and apply
  user authorizations without waiting for a separate continuation request.
<!-- edufy:agent-entrypoint:end -->
