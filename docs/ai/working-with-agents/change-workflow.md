# Trace and verify a change

State the observable result first. For a teacher accepting an AI homework suggestion, identify the initiating teacher, the school, the proposal under review and the record the teacher expects to change. These details determine which owners must participate and what a successful test must observe.

## Assign the work

1. **L0** Read `AGENTS.md`. For an ongoing program, read the local `plans/ACTIVE.md` when available to recover the agreed scope.
2. **L1** Run `php tools/bin/ctx locate <term>` to locate the request owner and any services supplying authorization facts or performing the final write.
3. **L2** Run `php tools/bin/ctx slice <op|Module>` or build a [compact module pack](./module-context) with `php tools/bin/context-pack <Module> --compact`.
4. **L3** Read the relevant files and lines from `files_to_read_l3`. Trace the normal entry point and use what you find to set the edit scope and acceptance case.
5. Give each contributor a bounded question, explicit files to edit and the acceptance case. Independent contributors can investigate caller and owner concurrently. Coordinate contract and generated-file edits through one contributor.
6. Review the diff against the traced path. Check replay, authorization and failure handling wherever the operation crosses a boundary.

### Give a test command to a delegated reviewer

The checked-in Claude agent pack includes a slice builder, test writer, verifier and reviewer under `.claude/agents/`. Supply the service, module, suite and filter in the assignment. The project override in `.claude/rules/edufy-reviewer-overrides.md` specifies the service harness.

## Select verification

Run the relevant module suite through the service test harness. For example, the AI owner's run request cases exercise actor and school validation, idempotent replay, changed input and recovery after a lost reply.

```sh
tools/bin/suite ai AiCore application --filter=RunRequestWireTest
```

When a contract changes, check its callers and run the contract and workspace checks. The impact selector can list affected services for an explicit file change. This example reads the path from standard input.

```sh
printf '%s\n' contracts/ai/http/v1/operations.json | php tools/bin/impact --files=-
php tools/bin/contracts check
php tools/bin/workspace check
```

Record the command, selected cases and result. Distinguish evidence from an owner-local test, a caller using a controlled HTTP response, and a scenario that actually boots both services. Use the [development guide](/development/) for suite selection and wider checks. Root `tests/` preserves migration evidence. The service harness selects the current executable cases.

## Maintain agent instructions

Edit shared agent guidance in `.ai/guidelines/agent-entrypoint.md`. The generator updates the shared sections of the root agent entry points and preserves their native sections. Run the generation and drift checks from the root.

```sh
bash scripts/build-agent-docs.sh
bash scripts/build-agent-docs.sh --check
```
