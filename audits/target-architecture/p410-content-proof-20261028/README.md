# P4.10 ContentStudio reservation boundary proof

The actual prepared ContentStudio `HttpCreditReservations` calls the real Billing
HTTP controller, Wire kernel, admission handlers and PostgreSQL persistence via
an in-process Guzzle transport. The fixture boots the Commerce application with
Billing only; it loads ContentStudio's adapter and three local port types from
source. No mock supplies the owner answer. A reserve-only **test** credential is
installed inside each test application.

Four distinct cases have passing evidence across two focused executions:

- The initial execution passed the lost-reply and exact-price cases. Its other
  two cases stopped on fixture inputs: a platform rejection had no explicit
  tenant context, and an invalid bearer was shorter than Wire's 32-byte minimum.
  [initial-proof.json](initial-proof.json) records **2 passed, 2 errors, exit 1**;
  [initial-proof-output.txt](initial-proof-output.txt) identifies each case.
- Only those two fixture inputs were corrected. Only the two affected names were
  rerun: **2 passed, 103 assertions, exit 0** in
  [corrected-proof.json](corrected-proof.json) and
  [corrected-proof-output.txt](corrected-proof-output.txt). The two unchanged
  passing cases were not repeated. This is not a single all-green four-case run.

The cases demonstrate:

- A `1.2501` credit estimate becomes exactly `12501` minor units with canonical
  wire unit `credit`; Billing retains its internal `XCR` compatibility currency.
  The owner resolves `school:<id>` to its own opaque credit account. The consumer
  receives a reservation handle and lease, with no invented account ID.
- A successful full-balance reservation and command receipt commit before the
  transport discards the reply. The consumer throws `wire:timeout:unknown`
  without retrying or releasing. An explicit retry with the original operation
  and a new correlation ID recovers the same handle and lease. Changing the
  price under that operation conflicts. A new operation cannot reserve even one
  additional minor unit. The held balance stays unchanged and no ledger debit
  is created.
- `0.0001` and the persisted account balance limit `9999999999.9999` reserve exact
  integer amounts. `900719925474.0993` reaches the real owner as
  `9007199254740993` minor units, beyond float's exact integer range, and is
  denied for insufficient credit. The large price is not inserted into Billing's
  narrower decimal balance column.
- Mismatched school subjects, a user subject, mismatched context, missing actor
  context and explicit platform context fail before transport IO. Reusing a
  school's operation for another school conflicts without disclosing the prior
  handle. A funded second school cannot cover the first school's held balance;
  it can independently reserve its own balance with a new operation.
- Real owner refusals map to typed `no_account`, `insufficient_credits` and
  `overdue_invoice` denials. Duplicate logical holders under the two accepted
  school aliases fail closed as `wire:conflict:not_applied`. An invalid service
  bearer cannot replay a committed success or mutate custody.

Executed test commands, from the repository root:

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p410content60d8c227 docker compose -f docker/compose.tools.yaml -p edufy-test-p410content60d8c227 --profile db run --rm --no-deps -T test module Billing --suite application '--filter=test_prepared_content_price_reservation_recovers_a_lost_committed_reply_without_duplicate_or_overspend|test_prepared_content_price_conversion_is_exact_for_one_unit_schema_limit_and_large_owner_denial|test_prepared_content_school_checks_and_owner_replay_cannot_cross_or_pool_school_accounts|test_prepared_content_real_owner_refusals_and_unauthorized_replay_fail_closed' --out=audits/target-architecture/p410-content-proof-20261028/proof.json
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p410content60d8c227 docker compose -f docker/compose.tools.yaml -p edufy-test-p410content60d8c227 --profile db run --rm --no-deps -T test module Billing --suite application '--filter=test_prepared_content_school_checks_and_owner_replay_cannot_cross_or_pool_school_accounts|test_prepared_content_real_owner_refusals_and_unauthorized_replay_fail_closed' --out=audits/target-architecture/p410-content-proof-20261028/corrected-proof.json
```

The first command initially stopped before running tests because the new test
needed a ledger status. That output remains in
[discovery-refusal-output.txt](discovery-refusal-output.txt), exit 2. After
registration the same command ran the four new cases. Its `proof.json` and
console output were renamed to `initial-proof.json` and
`initial-proof-output.txt` before the correction execution, preserving both
receipts. Formatting and project setup output is in
[setup-output.txt](setup-output.txt); final syntax, JSON, source hashes and
whitespace checks are in [final-checks.txt](final-checks.txt).

The fresh rootless Docker project kept `TEST_RUN_ID=p410content60d8c227` for its
whole lifetime and used `EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0`. PostgreSQL has tmpfs
storage, no published ports, and only the run's marked disposable database. The
runner traces show Commerce schema migrations and no foreign schema. It uses
the disposable cluster owner login; this does not prove runtime SQL grants.
The runner's deferred `CreditGateTest.php` was neither run nor counted as passing.

The generic runner trace labels contracts as fake-driver defaults and hashes
Billing/apps/packages, so those fields do not describe this explicit Wire
fixture's contract use or cover the manually loaded ContentStudio source.
[source-evidence.json](source-evidence.json) separately records final source and
contract hashes and identifies the passing cases in each actual receipt.

The earlier AI lost-reply proof `ccb34737` and all previous receipts remain prior
evidence, unchanged and unexecuted. No owner/client full suite, provider CLI,
snapshot, subagent or independent review was run. No production binding, grants,
cutover, schema or exported API changed. The gated legacy production pipeline,
its catalog aggregation, persisted consumer intent and separate-process service
delivery are outside this prepared-adapter proof. Both independent review rounds
are exhausted; this adds evidence, not a new ACCEPT. The withheld V1 acceptance
check and commit remain with the coordinator.
