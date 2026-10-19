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

Commerce registers this adapter and an owner-local table. Other mutable owners
still require owner-local atomic registry integration: owner IO/preparation must precede the transaction.
Do not wrap a network handler in a registry transaction. Minimum retention is
recorded; no automatic deletion discards unresolved obligations. Old memory
outcomes cannot be reconstructed: SQL guarantees require draining old handlers
for rollout/rollback. Query-only and closed surfaces are not implemented commands.

`Testing/ContractDouble` uses explicit double-only service authority. Its file
registry preserves the binding between HTTP requests. Neither double proves
business authorization. Tests run with `TEST_RUN_ID` and package-local PHPUnit.
