<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit .ai/guidelines/agent-entrypoint.md, then run `bash scripts/build-agent-docs.sh` at the generation checkpoint. It preserves native sections after the end marker.
- Apps-per-service (ADR-006/007/008): Laravel services in `apps/<service>/`, domain modules in `modules/<service>/<Module>/`, wire contracts in `contracts/<owner>/`, neutral chassis in `packages/{kernel,sdk,wire,outbox,runtime,testing}/`. Keep domain work inside the owning module.
- Context: L0 is this guide. L1: `php tools/bin/ctx locate <term>`. L2: `php tools/bin/ctx slice <op|Module>` or `php tools/bin/context-pack <Module> --compact`. L3: read `files_to_read_l3`.
- Scoped tests: `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`; batch: `tools/bin/suite --batch <tuples.json>`; direct: `php tools/bin/test module <Module> --suite <unit|application|integration>`. Run Laravel commands from the service app. Root `tests/` is a legacy migration ledger.
- Checks: `php tools/bin/sync-cells --check`, `php tools/bin/workspace check`, `php tools/bin/contracts check`, `php tools/bin/naming-lint --strict`, `tools/bin/isolation`, `tools/bin/gate`. Regenerate manifests with `php tools/bin/workspace manifest --write`.
- Preserve unrelated changes and `.private/` trees. Read `plans/ACTIVE.md` and `plan/EXECUTION.md`; clean up task-owned temp resources before finishing. Keep live suite logs under `storage/hybrid/`. Start AI/product context from `docs/ai/index.md`.

S00 Lock task scope and require nonempty evidence.
S01 Wire uses nonblocking transactional locks and replay fences.
S02 Canonicalize signed JSON with RFC 8785 and reject duplicate keys.
S03 Enforce monotonic deadlines and consume `#[\NoDiscard]` returns.
S04 Keep external I/O outside database transactions.
S05 Persist intent before remote effects and reconcile by operation ID.
S06 Fence outbox workers and retain uncertain outcomes.
S07 Require PG 19, fixed roles and pinned definer search paths.
S08 Verify tenant binding, set local GUCs and enforce InitPlan RLS.
S09 Ban session advisory locks and zero-seed hashes.
S10 Run immutable least-privilege containers on 4-Net Zero-Trust.
S11 Fail closed on identity proof and project boundary fields recursively.
S12 Hold data until custody, retention and PITR checks permit purge.
S13 Run all 12 gate steps and compare against approved N-1 contracts.
S14 Require nine AST collectors and fresh, complete per-cell facts.
S15 Resolve ownership from manifests and bound context output.
S16 Verify OCI attestations and cryptographically bind live evidence.
S17 Keep chassis neutral and scope predicates parameterized.
S18 Record benchmarks and reject skipped tests.
S21 Load zero vendor migrations automatically.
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
