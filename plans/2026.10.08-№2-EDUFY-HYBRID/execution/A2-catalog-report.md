# A2.0 composition compiler checkpoint

2026-10-08. Typed compiler and initial fragments are implemented. This is a
structural checkpoint: **40 / 2086 A1 IDs attributed, 2046 pending**. Source
closure statuses remain pending, actual runtime traces are not claimed.

## Authority and commands

Editable inputs are canonical `modules.json`, `profiles.json`, `packages.json`,
`kernel.json`, `contracts.json`, historical `registrations.json` and
`data-ownership.json`, plus exact fragments under `architecture/composition/`.
The compiler never boots PHP, invokes Composer, connects to DB/network, reads
neighbor repositories or turns the old plan JSON into runtime authority.

```sh
python3 scripts/hybrid/composition.py --write --allow-pending
python3 scripts/hybrid/composition.py --allow-pending
python3 scripts/hybrid/test-composition.py
```

The first command writes `architecture/manifests/{composition,activation,
capabilities}.json`. The second checks exact regeneration without writes.
Both explicitly allow incomplete attribution and report it. The strict command
`python3 scripts/hybrid/composition.py` currently fails with
`A1 registration coverage incomplete: 2046/2086`; this is the required result.
There is no flag which converts that result into A2 acceptance.

Latest checks: **22 read-only tests passed**, Python compilation passed,
scoped whitespace checks passed. Negative inputs exist only in memory:
unknown fields/kinds/roles/IDs, duplicate JSON keys/IDs, floats, stale source,
traversal, foreign source/provider/package/dependency, cycles, invalid pending
provider, unknown capability/A1 ID, unknown edge fields, accepted edge status
without coverage, and inert edges without concrete admission.

## Current compiled shape

There are **21 modules, 15 profiles, 56 process pairs and 241 records**.
`profiles.<runtime>` contains exact modules, normalized real model FQNs from
the canonical ownership inventory and a `processes` object. Every process has
ordered `providers`, `packages`, `aliases`, `config`, `records`,
`migration_paths`. Global `records` and `capabilities` are objects by ID.

`process.records` retains applicable `declaration_only` and `replaced` entries
so a known native registration can be denied before class resolution. Only
active/pending operation entries activate the relevant surface. Providers,
config and package loading cannot hide behind `pending_capability`.

Fingerprint is SHA256 of canonical UTF-8 JSON:
`{process:<selected process>,records:{referencedID:record}}`, recursively
sorted object keys, preserved list order, unescaped Unicode/slashes, compact
separators, floats forbidden. No fingerprint is embedded in that process.
The artifact receipt pins the projected file bytes and process fingerprints.

`framework.json` lists actual installed framework base/configured/boot/nested
providers, Carbon/Termwind providers, technical config, explicit health route,
middleware aliases and native command declarations. Deferred/when metadata was
read from 37 real provider objects through the pinned PHP 8.5.8 toolchain,
without calling their register/boot methods. Native commands initially remain
declaration-only; owner/role admission must be an explicit later decision.

`kernel.json` fragment activates the real `Edufy\Kernel\KernelServiceProvider`.
Initial owner fragments contain only their providers, existing local config,
migration paths, selected package roots/providers and pending capabilities.
They are starting inputs for the owner implementation lanes, not evidence that
their complete registrations or dependencies already work.

## Exact implementation interfaces for owner lanes

`scripts/hybrid/composition.schema.json` is the reviewable fragment schema;
`composition.py` additionally enforces ownership, source hashes, dependency
roles/DAG, package consumers and A1 references. Unknown fields are errors.

- Fragment: `{schema_version:1,runtime,modules,records:[...],capabilities:{...}}`.
  Keep existing IDs stable. Add typed records rather than broad wildcards.
- Common record: `id,a1_ids,kind,processes,target,source,disposition,capability,
  depends_on`; optional `provider,reason,replacement_id`.
- Source: `{path,sha256}` with optional `symbol,line`; hashes refer to current
  executable source. A1 activation stores historical source evidence separately.
- Provider: exact FQN target and `registration_mode` = base/configured/boot/
  nested. Optional `deferred:[abstract]`, `when:[event]` default to no deferred
  registrations; an actual unexpected deferred provider fails cache compilation.
- Route: exact `provider`, `action` FQN@method, normalized `uri`, ordered
  `methods` (GET includes HEAD), optional source `path`. Middleware: alias
  target plus exact `provider,class`. Framework HttpKernel aliases have no
  owner provider and are admitted only outside provider scope.
- Command: command-name target, exact `class`, optional full `signature` for
  an unavailable adapter. Do not instantiate an unavailable business command.
- Config: exact top-level key target plus `path`; selected path order is the
  override order. Migration: exact `path`, normally console only.
- Settings/attachment callback records use
  `callbacks:{name:{path,line,sha256}|null}`. Kernel registrars compare the
  real reflected callback with the named descriptor and current provider scope.
- Pending executable operation: `disposition:"pending_capability"`, existing
  capability ID and owning reason. Capability entry is
  `{available:<bool>,owner:<canonical runtime>,reason:<nonempty string>}`.
- Each referenced A1 ID appears in activation with current target IDs,
  dispositions and roles. Uncovered IDs remain explicit pending attribution;
  an `app()` call inside an action is not automatically an active registration.

After authorized source edits, update that fragment's exact source/callback
hashes and recompile. There is no automatic hash-refresh command which could
silently approve changed semantics. Root owns common framework/kernel fragments;
owner lanes own only their named fragments and module code.

## Source coverage interface retained for root

Optional root-owned input `architecture/composition/source-edges.json`:

```json
{
  "schema_version": 1,
  "source_edges": {},
  "source_edges_status": {"school": "pending"},
  "coverage": {"path": "<reviewed coverage JSON>", "sha256": "<bytes hash>"}
}
```

All 15 exact status keys are required if the input exists. Missing input means
all pending. `coverage` is optional only while no status is accepted. Compiler
copies it as `composition.source_edges_coverage`; it checks bytes, shape and
references, not semantic acceptance. No input or accepted status was created
at this checkpoint.

Edge fields: `runtime,source,target,load_stage`, optional `id,reason`; stage is
declaration/boot/active_resolution/inert_body. Inert edges additionally require
`seam_id,operation_id,admission_record_ids,proof`. Proof is a hashed file
descriptor; proof subjects and their negative execution evidence live inside
that immutable JSON. Admission IDs must resolve to the same owner's pending
executable records. Source/coverage floors and semantic proof verification are
root/artifact-verifier work, and **an accepted status alone is not sufficient**.
Physical artifact verification must still close actual declaration/boot/active
classes and validate proof subjects before accepting inert retained bodies.

Keep source statuses pending until that semantic gate exists and passes.
Final owner trace equality, 112 cold/cached runs and artifact physical exclusion
are separate integrated A2 acceptance gates.
