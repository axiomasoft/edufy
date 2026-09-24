# P3.3 design delta review — 2026-09-24

**Scope:** bounded pre-execution review of the P3.3 carrier normalization
explicitly required by the post-P3.2 handoff. This is not a new full review of
all 28 items. The independent audit for the unchanged plan design remains the
evidence for scope, dependencies, routing and validation outside this delta.

**Delta:** P3.3 now addresses the terminal P2 phase through
`phases/P2/P2.closed.md` in both `Inputs` and `Required Reads`. Its six declared
`Files` paths are individually delimited so the evidence-graph parser can
distinguish paths from `(new)` annotations. The declared path set, annotations,
`Scope Included`, `Scope Excluded`, implementation rules, validation and
deliverables are unchanged.

**Checks:** the P3.3 state and bundle were regenerated from the normalized
carrier. `plan-lint.py ... --baseline HEAD --gate new` reports zero new errors
and zero warnings. The remaining two diagnostics belong to the already GREEN
P3.1 carrier and are preserved as the documented foreign baseline. A direct
diff review found no change to P3.3 execution authority, route or acceptance.

**Findings:** none in the bounded delta.

**Limit:** this owner-directed normalization review is a transparent exception
for the new fingerprint. It does not claim a second reviewer or a new
independent full-plan audit. Product acceptance still requires P3.3's declared
validation evidence and terminal event.

## Portability rebind

Pre-mutation admission then exposed the remaining legacy declaration form:
P3.3's existing `Inputs` and `Required Reads` paths were not backtick-declared,
so Task Contract compiled no committed execution inputs. The same paths are now
delimited, and the shorthand `ModuleRegistryReader.php` is resolved to its
existing repository path. No input was added or removed. The state and bundle
were regenerated, baseline lint still adds no errors, and this bounded review
remains limited to syntax/addressability.
