# Scoped verification

All Docker commands use `DOCKER_HOST=unix:///run/user/1000/docker.sock`,
`EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46ic_79944889` and
`docker compose -f docker/compose.tools.yaml -p edufy-p46ic-79944889`.
The run ID stays fixed through project cleanup. The disposable PostgreSQL belongs
only to this project; these unit tests run without a database connection.

1. `--profile db run --rm test module Notifications --suite unit
   --filter=HttpPolicyIntentsTest
   --out=audits/target-architecture/p46-intent-clients-20261028/notifications-tests.json`
   exited 0: 45 passed, 420 assertions, no failures/errors/skips.
2. `--profile db run --rm test module Files --suite unit
   --filter=HttpPolicyIntentsTest
   --out=audits/target-architecture/p46-intent-clients-20261028/files-tests.json`
   exited 0: 45 passed, 420 assertions, no failures/errors/skips.

Both exact new test paths were registered in `active.files` in the test ledger
before the first run. The harness synchronized its ignored vendor copies and
rebuilt autoload metadata automatically. No existing test class was rerun.

Each class uses the real Wire client and owner schemas, replacing only HTTP
transport. Negative cases reject foreign school/policy/intent/batch/caller,
missing fields, invalid retention/status/receipt, pending envelopes, mismatched
transport operation IDs, malformed JSON and 401/403/404/409/503 responses. Inputs
with absent or noncanonical identity and an absent credentialed client never
send. Lost replies and connect failures preserve unknown/not-applied diagnostics,
never automatically retry and retain the original identity on explicit retry.
Read uses a fresh transport operation and never falls back to earlier data.
Both ports remain unbound and expose only acquire/read.

`syntax.txt` records successful `php -l` checks of all six new PHP files.
`formatting.txt` records Pint for those files only; the only correction reordered
Files test imports after its passing run, with no behavior change.
`imports.txt` records the introduced imports and their owning-module, chassis,
third-party or PHP builtin classification. No foreign module internals are used.
`diff-check.txt` records `git diff --check` (exit 0).

No schema/operation catalog, composer metadata or runtime binding changed, so no
contract/workspace generation is required. Existing owner Wire test receipts are
prior evidence under `audits/target-architecture/p46-intent-wire-20261028/` and
were not rerun. No withheld V1, full suite, snapshot, provider CLI or subagent was
used. V1 acceptance and committing belong to the coordinator.

Trusted provider completion, authoritative census and batch/execution eligibility
remain absent. These prepared clients do not close those gaps or enable deletion.
