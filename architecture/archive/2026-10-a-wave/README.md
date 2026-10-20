# October 2026 wave A archive

These migration snapshots are retained for historical evidence. Their paths, hashes, scheduling references and
implementation obligations describe wave A and are not inputs to current gates. The JSON files are moved unchanged.

From `architecture/ledger/`:

- `hybrid-progress.json`
- `code-links.json`
- `data-links.json`
- `closed-iteration-debt.json`

From `architecture/manifests/`:

- `contracts.json`
- `foundation-crosswalk.json`
- `kernel.json`
- `packages.json`
- `requirement-transitions.json`
- `baseline-findings.json`

Current checks use `contracts/*/http/v1/operations.json`, module `composer.json` PSR-4 maps and
`apps/*/service.json`. `contracts check` validates every declared consumer interface, method and optional
unavailable-adapter file, and keeps checking client calls against declared operations. Unreferenced
`CapabilityUnavailable` adapters are counted in its summary, without failing the gate. Frozen pending-capability
debt and manual runtime-link markings are retired with these snapshots.

TableOwnership still uses `architecture/manifests/data-ownership.json` and the unchanged
`architecture/ledger/table-ownership-baseline.json`. Its eight unique blocked foreign-SQL pins are preserved in
`data-ownership.json` under `blocked_foreign_sql`, with the same service, table, file, line, AST offset and literal hash.
Only those exact literals are exempted; new SQL in the same file still fails.

`architecture/ledger/test-migration.json` remains an input to `tools/bin/test`. Current ownership, module, profile,
capability, private-package, resource-budget and version-exception manifests remain in place.
