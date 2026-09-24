# P3.2 — commit, delivery and race evidence

Date: 2026-09-24. Durable run:
`0f27886271e0163d02887d063cea0902e934dc2455655794f15aa3c9a186a192`.

## Isolated resources

All commands entered through the P2.1 guard. `p3_boundary_a`,
`p3_boundary_b` and the final reverse-order `p3_boundary_c` resolved to
`edufy_<run>_test` on `pgsql:5432` and to their own
`storage/framework/testing/runs/<run>` roots. Creation, preflight and the
declared `migrate --force` command returned exit 0. Cleanup returned exit 0
for every run; a final PostgreSQL catalog query and filesystem check found
none of the three owned databases or storage roots. No shared dev/prod
resource was selected or removed.

## Commit and rollback boundary

`TransferBoundaryTest` runs under `Tests\TestCase` without
`RefreshDatabase`. It opens an outer real PostgreSQL transaction around the
production `transfer.complete` action and reads through an independent PDO
connection.

- Before commit, backend `32394` observed the coordinator as `approved`,
  `completed_at = null`, and zero `contingent.transfer.completed` rows for
  the transfer.
- After commit, a reopened connection on backend `32395` observed
  `completed`, non-null `completed_at`, one matching outbox row and donor A
  enrollment `left`. The writer backend was `32368`.
- The production late class-closure rejection left the coordinator
  `approved`, donor A active and the matching completed outbox count at zero;
  observer backend `32366` supplied the reverse-order evidence.

This separates an uncommitted domain write from durable published intent.

## Delivery and duplicate processing

The completed event was observed through four distinct states:

| State | Observation |
|:--|:--|
| published | one `domain_event_outbox` row with `status=pending` after commit |
| claimed | `OutboxRelay::sweep()` returned 1, row became `delivering`, and one `DomainEventDeliveryJob` existed in the run-scoped database queue |
| consumed | the real `notify.route_event` binding wrote one `domain_event_inbox` row and one Notification carrying the same `event_id` |
| delivered | after a real `queue:work database --once`, the outbox row became `delivered` |

The test enqueued the exact same delivery job a second time and ran a second
real one-shot worker. Both workers exited 0; inbox remained 1, the
event-addressed Notification count remained 1, and the queue became empty.
No Queue fake or replacement consumer participated in this proof.

## Concurrent writers

`tests/Feature/Contingent/Transfer/concurrency.php` now derives its database,
storage, queue and cache configuration from `TestResourceGuard`; it has no
hardcoded `edufy_test`. The Integration wrapper starts that existing proof as
a subprocess and enforces a 60-second timeout.

On `edufy_p3_boundary_c_test`:

- duplicate initiation workers/backends `32312` and `32313` both reached the
  advisory-lock barrier; exactly one succeeded and one was rejected;
- recipient acceptance workers/backends `32314` and `32315` both reached the
  barrier; exactly one succeeded and one was rejected;
- persisted result was one active B episode, one approved coordinator, one
  still `pending_recipient`, and one
  `contingent.school_enrollment.opened` outbox row;
- donor A and independent C active episodes remained present.

The barrier PID set and worker-reported PostgreSQL PID set are asserted equal,
so the test cannot pass through a serial fallback.

## Commands and results

| Carrier | Result |
|:--|:--|
| `make test-env-create TEST_RUN_ID=p3_boundary_a` | exit 0 |
| `TEST_RUN_ID=p3_boundary_a make test-preflight` | exit 0; `TEST_RESOURCE_OK edufy_p3_boundary_a_test` |
| `TEST_RUN_ID=p3_boundary_a make test-artisan ARGS="migrate --force"` | exit 0 |
| boundary file, final current-code run on `p3_boundary_b` | exit 0; 3 tests, 35 assertions |
| race file, final current-code run on `p3_boundary_b` | exit 0; 1 test, 12 assertions |
| reverse order on fresh `p3_boundary_c`: race then boundary | both exit 0; 1/12 then 3/35 |
| `--testsuite=Integration --list-tests` | exit 0; exactly four P3.2 test IDs, each listed once |
| scoped Pint, PHP syntax and `git diff --check` | exit 0 |
| destroy `p3_boundary_a`, `p3_boundary_b`, `p3_boundary_c` | each exit 0; owned database and storage absent afterward |

## Bounded repair and remaining P6 modes

The first delivery carrier reached the tenant SQL guard and was rejected
because the test queried a JSON path directly on a school-scoped table. The
test now performs an ordinary scoped Eloquent read and filters the already
decoded payload in memory. The second occurrence in the Notification assert
received the same repair. The exact boundary carrier was rerun green; no
production tenancy exception or relay behavior changed.

P3.2 does not claim transport crash coverage, worker kill during handler
execution, claim expiry timing, dead-letter exhaustion or operator replay.
Those relay recovery and crash-window modes remain P6 scope. This item proves
commit visibility, rollback, actual consumer delivery, duplicate suppression
and deterministic concurrent-writer outcomes.
