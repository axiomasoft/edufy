# Build a module context pack

Start with a concrete domain action. For example, a request to change how a teacher records a mark starts in Journal. A request to change how an AI proposal becomes confirmed starts in AiCore. Use the [product guide](/product/) to identify the action and the [architecture guide](/architecture/) to locate the owner.

## Read context in four levels

1. **L0** Read `AGENTS.md` for the repository boundaries and tool entry points.
2. **L1** Run `php tools/bin/ctx locate <term>` to find the owner by module, table, operation or symbol. For marks, start with `php tools/bin/ctx locate jrn_marks`.
3. **L2** Run `php tools/bin/ctx slice <op|Module>` for the action's entry points, bindings, dependencies and test commands. For a module, `php tools/bin/context-pack <Module> --compact` writes `summary.md` and `slice.json` in its context directory.
4. **L3** Open the relevant paths and line ranges reported under `files_to_read_l3` in `ctx slice --json` or the compact pack's `slice.json`. Follow the owner and caller paths needed for the change.

## Generate the pack

Generate a full pack when the compact slice leaves questions about ownership, routes or dependencies. Run the command from the repository root using the module's case-sensitive name. The generator reads the checked-in module card and dependency graph, the service manifest, the module's context document and the owner's wire catalog. It runs with PHP alone.

```sh
php tools/bin/context-pack Journal
```

Open `.context/Journal/`. To collect a separate copy for a named task, pass `--task=homework-review`. This writes to `.context/homework-review/`.

| Question | Where to look in the pack |
| --- | --- |
| What does this module own? | `context.md` gives the vocabulary and invariants. `module.json` identifies the service, source directory and declared operations. |
| Where does the application run? | `service.json` lists the host, its modules, processes and provided or consumed operations. |
| Which code receives the call? | `entrypoints.txt` lists discovered route files, console code and internal presentation files. Follow the handler to the application action. |
| Which service supplies a fact? | `dependencies.json` lists local module dependencies and outbound HTTP operations. `contracts.json` points to the request and response schemas. |
| Who may change this data? | `owned-tables.json` identifies the module's tables. `migrations.txt` locates the files that define their shape. |
| How do I test this module? | `tests.txt` gives the three module suite commands. Check the service manifest for declared absent suites. |

## Follow a boundary

For a Journal homework review, the Journal card maps its task confirmation port to `ai.runs.decide`. Follow that ID from the caller port to `contracts/ai/http/v1/operations.json`. Read the schemas, the owner's handler and the caller's service-provider binding. The catalog describes what can travel on the wire. The binding and deployment configuration determine whether a particular caller can use it.

For events, read the producing and consuming services' `service.json` files. Event consumption belongs to the service in the generated graph. Locate the subscription and handler before assigning the effect to a module.

## Resolve conflicting information

Treat a module context document as an entry point. Check statements about availability against current routes, provider bindings and the relevant tests. Some context documents include historical checkpoints. If the generated graph differs from current source, run `php tools/bin/workspace check`. Regenerate changed cards with `php tools/bin/workspace manifest --write` after editing their source declarations, then rebuild the pack.
