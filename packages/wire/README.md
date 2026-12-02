# Wire owner command replay

`HandlerRegistry::bind` takes a third callback for every command. The callback
checks current permission to receive the result and returns a stable canonical
actor or explicitly authorized service binding. It must not mutate domain state.
Queries keep their authorization in the handler.

`WireKernel` authorizes before looking up a stored command. A renewed short-lived
credential can identify the same actor; another actor cannot adopt the operation.
The outcome stores only the opaque binding, never the credential. Missing command
authorizers and legacy outcomes without a binding fail closed. Authorization
failures do not overwrite the original outcome or repeat the handler.

Current owners register all their bound command authorizers. A service-only
binding preserves an existing service operation; it does not manufacture holder,
object or end-user permission. Each owner remains responsible for those rules.

`AtomicIdempotencyRegistry` adds a local command transaction after authorization.
`PostgresIdempotencyRegistry` serializes caller/operation, stores the opaque binding
and outcome, and rolls back local effects on an unknown/5xx response. Inject
queries and transactions from the same guarded connection; direct PDO access is
unnecessary. The handler must keep definitive rejections free of partial effects.

After current authorization, a fresh command runs `prepare` outside the transaction.
An exact retained command runs the optional read-only `observeReplay` callback there.
Under the command lock, both paths revalidate authority and check the receipt again.

With fast-fail enabled, a held command lock returns HTTP 409 `conflict` with reason `command_in_progress`,
`retryable=true`, `outcome=unknown` and `Retry-After: 1`. This response never enters
`*_wire_commands`. `WireClient` exposes the delay as `retryAfterSeconds` and makes
one attempt. The caller can reconcile or retry with the same operation ID.
Set `WIRE_IDEMPOTENCY_FAIL_FAST=0` during a rolling deployment to retain blocking
locks while rolling out fast-fail. Unset it to enable fast-fail.

Commerce registers this adapter and an owner-local table. Other mutable owners
still require owner-local atomic registry integration: owner IO/preparation must precede the transaction.
Do not wrap a network handler in a registry transaction. Minimum retention is
recorded; no automatic deletion discards unresolved obligations. Old memory
outcomes cannot be reconstructed: SQL guarantees require draining old handlers
for rollout/rollback. Query-only and closed surfaces are not implemented commands.

`Testing/ContractDouble` uses explicit double-only service authority. Its file
registry preserves the binding between HTTP requests. Neither double proves
business authorization. Tests run with `TEST_RUN_ID` and package-local PHPUnit.

The Billing durability suite exercises real credit reservations and needs PHP's
BCMath extension in the process running Pest. From the workspace root, build the
repository's tools image and run the owner integration suite.

```sh
EDUFY_TOOLS_UID="$(id -u)" EDUFY_TOOLS_GID="$(id -g)" docker compose -f docker/compose.tools.yaml build tools
tools/bin/suite commerce Billing integration --filter=WireDurabilityTest
```
