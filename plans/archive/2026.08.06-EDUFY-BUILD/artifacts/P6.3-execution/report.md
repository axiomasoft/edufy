# P6.3 — execution evidence

- FSM-04 implements all five named edges: `request`, `take_in_review`,
  `approve`, `finalize`, and `cancel`.
- FSM-05 implements four class edges and three named group edges.  Group
  reassignment closes the historical interval and creates its successor through
  the public SchoolOrg contract; Contingent has no direct table access.
- Final expulsion uses `EnrollmentService`, publishes the durable event, and
  routes it as `enrollment`; class and group transitions route as `schedule`.
- P7/P10 consumers remain responsible for their actual section and social
  effects.  P6.3 publishes the sufficient domain events in the same transaction.

## Validation

- `make test-preflight` — green.
- `make test ARGS="--testsuite=Feature --filter='(ExpulsionTransition|ClassTransferTransition)'"`
  — 9 passed, 22 assertions.
- `make test ARGS="--filter=ContingentFoundation"` — 14 passed, 137 assertions.
- `rg -n "org_class_group_members" Modules/Contingent/src` — no matches.
- `bash scripts/check-carry-forward.sh` — green (`missing=0`).
- `make test ARGS="--testsuite=Feature"` — 261 passed, 1496 assertions.
