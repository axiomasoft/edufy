# A2 compiler bounded repair — R1

2026-10-08. Edufy only: verified cwd and Git root `/home/vostrikov/projects/edufy`.

Changed `scripts/hybrid/composition.py` and its read-only regression suite `scripts/hybrid/test-composition.py`. No generated manifests, source-edge classifications, application sources, database or container state were changed. No commits.

The compiler now checks every kind-specific `path` for traversal, symlinks, existence and ownership. Non-migration paths must exactly match the hashed registration source. Executable class fields, handler events, class-shaped binding abstracts and deferred/when entries resolve to actual declarations, using Composer PSR-4 maps and exact kernel/contract exports. Provider target declarations must exactly match the hashed record source, and an optional provider field must equal the target. All current framework, nested, kernel and owner provider descriptors pass this agreement check. Ownership and package consumer restrictions apply to the resolved file, rather than accepting a namespace prefix. Export descriptors are hash-checked and cannot fall back to a different physical source.

Replacement records must exist, belong to the same owner or shared composition, retain the same kind, be executable, cover all replacing process roles and have no replacement/dependency cycles. Settings and attachment records require their registering provider and the registrar's named callback set. Non-null callback descriptors require exactly `path,line,sha256`, valid current hashes, a line within the file and the registering source path. Known-kind field allowlists remain strict.

Actual commands and outcomes:

- `python3 scripts/hybrid/test-composition.py`: **33 tests passed**, preserving all 22 original tests. New cases cover traversal/foreign route and command paths, nonexistent own provider, foreign event/abstract/replacement, replacement kind/roles/cycle, callback fields/names/provider/ownership, source symlinks, actual declaration mismatch and same-owner provider source substitution. Positive cases cover framework composition, lazy string bindings, declaration-only command skeletons, named settings callbacks and nullable attachment callbacks. Mutated catalogs exist only in memory; symlink and declaration probes use mocks without filesystem writes.
- `python3 scripts/hybrid/composition.py --allow-pending`: exit 0; 21 modules, 15 profiles, 56 process pairs, **241 records**, **40 mapped A1 registrations**, **2046 pending** out of 2086. Existing generated composition comparison still passes without `--write`.
- `python3 scripts/hybrid/composition.py`: exit 1 as required, `A1 registration coverage incomplete: 2046/2086`.

Remaining dependencies: independent foundation review and root integration of `provider` into the JSON schema required lists for settings/attachment; owner registration attribution and separate source-coverage classification; runtime trace remains not run. This repair does not claim A2 completion or source closure. Root owns any eventual compiler `--write` integration.
