# P4.6 intent Wire preparation

The owner protocol is specified in `contracts/platform/policy-intent-protocol.md`.
Only acquire/read are implemented. Completion remains absent because no trusted
durable receipt resolver or confirmed terminal outcome verifier exists at this
boundary. An authoritative census and batch/execution eligibility also remain
unproved. No destructive consumer activation is claimed.

`PolicyIntentWireTest` is registered as an active Platform application test before
its first run. The scoped run uses the rootless Docker socket, UID/GID 0 and one
stable Compose project/run ID (`p46iw_f9efbb15`). No existing passing owner suite
is rerun; prior owner-local receipts remain under
`audits/target-architecture/p46-policy-intent-20261028/`.

New negative cases cover explicit per-operation grants, exact school/policy and
caller custody, malformed grants/identities, receipt assertions, unavailable
completion and policy-write exclusion. Lost-commit-response recovery and retry
after Wire cache removal exercise independent durable intent custody.

Evidence: `generation.txt`, `scoped-tests.txt`, `scoped-tests.json`, and
`syntax.txt`. The coordinator owns the withheld V1 acceptance and commit.
