# P4.1 addressability delta review — 2026-09-24

**Scope:** bounded review of the P4.1 `Required Reads` normalization required
by the post-P3.3 handoff. This is not a new full review of all 28 items; the
prior independent audit remains authoritative outside this exact delta.

**Delta:** the eight already-declared reads now use their existing repository
paths. The shorthand `ADR-004 §Decision`, `19_MODULE_MAP.md`,
`ModuleRegistryReader.php`, `TableOwnershipRule.php` and
`TableOwnershipResolver.php` were expanded to unique current paths. No read was
added or removed. P4.1 intent, scope, files, implementation rules, validation,
deliverables, route and execution authority are unchanged.

**Checks:** every normalized path exists; the P4.1 bundle builds and passes its
freshness check. `plan-lint.py ... --baseline HEAD --gate new` reports zero
errors and zero warnings. Direct diff review shows only path delimiters and
expansions in `Required Reads`.

**Findings:** none in the bounded delta.

## Routing repair

The delivery/lint gates exposed a pre-existing routing contradiction after the
paths became addressable: the declared P4.1–P4.2 batch required the handoff to
name both items, while P4.2 cannot build before P4.1 materializes
`findings/P4-boundaries.md`. The route is therefore split into sequential
`solo` P4.1 and P4.2 invocations, both retaining `frontier/high` and `full`
review. This changes no item scope or acceptance; it makes the declared
producer dependency executable and fail-closed.

**Limit:** this owner-directed syntax/addressability review rebinds the design
fingerprint without claiming a second independent full-plan audit. P4.1/P4.2
product acceptance still requires their declared runtime validation.

## Files token rebind

The P4.1 execution admission subsequently exposed three `Files` entries where
the `(new)` annotation was parsed as part of the repository path. The paths are
now backtick-delimited and the annotations remain outside the tokens. No path,
scope, validation command, routing decision, dependency, or product contract
changed. This bounded owner-directed rebind reuses the prior design review and
does not claim a new independent full-plan audit.
