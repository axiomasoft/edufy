# P4.6 prepared intent declarations

Platform already provides the two exact owner operations. Both operations now
declare the Files and Notifications consumer-local ports and existing HTTP
adapters, and both service manifests declare consumes. OpenAPI consumers and
workspace contract/graph/catalog provenance are regenerated. No schemas change.

The adapters use two complete literal Wire operation identifiers. Unavailable
errors use the same owner operation identifiers, removing the consumer prefix.
Payload, fixed caller/policy, machine school scope and purpose, acquire identity,
fresh read transport identity, retry and response validation retain their prior
semantics. The shared private test repository-root lookup avoids duplicating
fixture discovery.

## Scoped verification

All Compose commands use rootless
`DOCKER_HOST=unix:///run/user/1000/docker.sock`, UID/GID 0, the project
`edufy-p46decl-670176d6` and stable `TEST_RUN_ID=p46decl_670176d6`.
The tools service runs with `--no-deps`; no database or provider is contacted.
The network created for this project was removed by its own Compose down.

- Both scoped module commands exited 0: 8 tests / 177 assertions each, no
  failures, errors or skips. Full output and harness JSON receipts are adjacent.
- The added declaration/error test is a negative regression for absent
  consumes/ports/OpenAPI consumers, fabricated consumer-prefixed error IDs and
  dynamically assembled Wire operation names. It also checks the port is
  unbound and the app capability catalog has no enabled operation entry.
- Selected existing cases cover exact outgoing envelopes, an explicit retry
  after each of two transport failures, invalid input without a send, and
  foreign caller, pending result and HTTP 403 refusals. No complete parameterized
  class or unchanged passing suite was rerun.
- Existing active ledger entries at
  `architecture/ledger/test-migration.json:32739` and `:32747` register these
  same test files. No new module test file was created.
- Prior full-class receipts (45 tests / 420 assertions per module) remain
  historical evidence under
  `audits/target-architecture/p46-intent-clients-20261028/`; they were not rerun.
- Scoped Pint exited 0 on the four changed PHP files before testing.
- `verify-boundaries.py` exited 0. It verifies operation metadata beyond ports
  is unchanged, manifests only add consumes, four schemas and default
  providers/config/credentials/grants/capability catalogs are unchanged, generated
  graph/module consumers match, and no imports were introduced.
- `git diff --check` exited 0 (empty output in `diff-check.txt`).

The global contract exporter also found pre-existing generated drift in
`contracts/ai/http/v1/openapi.generated.json` and
`contracts/moderation/events/asyncapi.generated.json`. Those generated changes
were restored to starting HEAD; only the required Platform document is retained.
`unrelated-export-drift.txt` records their diff sizes. The exporter log records
its original successful execution, not a claim that the final entire contract
tree passes export checking. Workspace generation changed the global manifest
source fingerprints, so each shipped app module catalog and the module map
receive the required matching fingerprint.

V1 is withheld and belongs to the coordinator; it was not run. No broad check,
snapshot, worktree, subagent, direct provider CLI, production data, commit, push
or merge was used. Provider completion verification, execution eligibility and
deletion activation remain outside this preparation.

## Exact test commands

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46decl_670176d6 docker compose -f docker/compose.tools.yaml -p edufy-p46decl-670176d6 run --rm --no-deps -e TEST_RUN_ID=p46decl_670176d6 tools tools/bin/test module Notifications --suite unit '--filter=HttpPolicyIntentsTest::test_(prepared_declarations_and_errors_name_exact_owner_operations_without_activation|exact_machine_custody_and_current_reads_never_authorize_or_cache|missing_credentials_and_noncanonical_identity_never_send|explicit_retry_and_read_keep_original_identity_after_transport_failure)|HttpPolicyIntentsTest::test_incomplete_foreign_pending_and_malformed_responses_fail_closed.*(foreign caller_service|pending protocol result|owner refusal 403)' --out=audits/target-architecture/p46-intent-declarations-20261028/notifications-tests.json > audits/target-architecture/p46-intent-declarations-20261028/notifications-tests.txt 2>&1
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p46decl_670176d6 docker compose -f docker/compose.tools.yaml -p edufy-p46decl-670176d6 run --rm --no-deps -e TEST_RUN_ID=p46decl_670176d6 tools tools/bin/test module Files --suite unit '--filter=HttpPolicyIntentsTest::test_(prepared_declarations_and_errors_name_exact_owner_operations_without_activation|exact_machine_custody_and_current_reads_never_authorize_or_cache|missing_credentials_and_noncanonical_identity_never_send|explicit_retry_and_read_keep_original_identity_after_transport_failure)|HttpPolicyIntentsTest::test_incomplete_foreign_pending_and_malformed_responses_fail_closed.*(foreign caller_service|pending protocol result|owner refusal 403)' --out=audits/target-architecture/p46-intent-declarations-20261028/files-tests.json > audits/target-architecture/p46-intent-declarations-20261028/files-tests.txt 2>&1
```
