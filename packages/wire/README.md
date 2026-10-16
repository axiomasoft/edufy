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

`InMemoryIdempotencyRegistry` is still process-local. F04 authorization does not
provide F05 durability or atomicity with mutation. A production durable registry
must share one local transaction with the effect/audit/outbox; owner IO and
result authorization must remain outside that transaction. Do not add a blanket
transaction around network handlers.

`Testing/ContractDouble` uses explicit double-only service authority. Its file
registry preserves the binding between HTTP requests. Neither double proves
business authorization. Tests run with `TEST_RUN_ID` and package-local PHPUnit.
