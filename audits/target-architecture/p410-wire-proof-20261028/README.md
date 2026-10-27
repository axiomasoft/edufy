# P4.10 focused reservation boundary proof

The prepared AI `HttpCommerceReservations` adapter calls the real Commerce HTTP
kernel, reservation handlers, admission logic and PostgreSQL persistence through
the existing in-process fixture pattern. Only the consumer port types and adapter
are loaded from AI source; no foreign app, ORM, provider or binding is loaded.

The two new tests passed: **2 cases, 50 assertions, exit 0**. The canonical runner
receipt is [proof.json](proof.json); console output is [proof-output.txt](proof-output.txt).

- A real full-balance reservation and command receipt commit before the transport
  discards the owner reply. The consumer reports `unknown` without retrying
  automatically. An explicit retry with the same operation and payload recovers
  the same reservation and lease through the owner's replay response.
- Reusing that operation with a changed amount is rejected. A competing operation
  cannot spend the held balance. One reservation remains, with no ledger debit.
- The test credential permits reserve only. Capture is forbidden, and a cached
  reserve response cannot be replayed with an invalid bearer. Neither refusal
  changes reservation custody or balance.

Executed command (only the two new names):

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p410wire2d030af8 docker compose -f docker/compose.tools.yaml -p edufy-test-p410wire2d030af8 --profile db run --rm --no-deps -T test module Billing --suite application '--filter=test_prepared_ai_reserve_recovers_a_lost_committed_owner_reply_with_the_same_operation|test_prepared_ai_reserve_credential_cannot_capture_or_replay_without_authentication' --out=audits/target-architecture/p410-wire-proof-20261028/proof.json
```

This used a fresh rootless Docker PostgreSQL project. `TEST_RUN_ID` stayed
`p410wire2d030af8` for its lifetime. Initial formatting/vendor setup with container
UID 1000 failed on bind-mount permissions; container UID 0 maps to the host owner
under rootless Docker and resolved the setup. Both failed and successful setup
logs are retained in [setup-output.txt](setup-output.txt). The focused test itself
ran once. Its runner also reports the existing deferred `CreditGateTest.php`
(`pending:ai.owner-runtime-acceptance`); that test was not executed or counted as
passing.

Existing owner and client tests were not rerun. Their recorded receipts remain
prior evidence, including the earlier U6 Billing/client receipts referenced in
`architecture/ledger/test-migration.json`. This proof does not add an independent
review or claim a new ACCEPT. It does not activate consumer bindings, cutover,
grants or production writes. It proves the in-process HTTP boundary and committed
owner behavior, not separate-process service delivery or runtime database grants.
The withheld V1 acceptance check and the commit remain with the coordinator.
