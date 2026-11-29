# Trace and verify a change

State the observable result first. For a teacher accepting an AI homework suggestion, identify the initiating teacher, the school, the proposal under review and the record the teacher expects to change. These details determine which owners must participate and what a successful test must observe.

## Assign the work

1. Read the shared instructions in `AGENTS.md`. For an ongoing program, read the local `plans/ACTIVE.md` when available to recover the agreed scope.
2. Build a [context pack](./module-context) for each affected module. Identify the owner of the original request, any remote facts needed to authorize it and the owner of the final write.
3. Give each contributor a bounded question, explicit files to edit and the acceptance case. Independent contributors can investigate the caller and owner concurrently. Coordinate contract and generated-file edits through one contributor.
4. Review the resulting diff together. Follow the request through the normal entry point and check replay, authorization and failure handling wherever the operation crosses a boundary.

### Give a test command to a delegated reviewer

The checked-in Claude agent pack includes a slice builder, test writer, verifier and reviewer under `.claude/agents/`. Some generated prompts still assume a single root Laravel app. Supply the service, module, suite and filter in the assignment. The project override in `.claude/rules/edufy-reviewer-overrides.md` names the current service harness. Use that command when interpreting results from the generated templates.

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
