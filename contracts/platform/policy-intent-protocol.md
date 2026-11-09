# Policy intent machine custody (preparation only)

Platform exposes `platform.policy_intents.acquire` (command, POST
`/internal/v1/policy-intents/acquire`) and `platform.policy_intents.read` (query,
POST `/internal/v1/policy-intents/read`) through the existing authenticated Wire
kernel. There is no completion operation or route.

Both operations require a service bearer with its own explicit operation
allowlist, no actor credential, and school scope owned by `platform`. Scope ID
must be a canonical lowercase school UUID. Purpose must be `policy_intents.acquire`
or `policy_intents.read`, respectively. Platform also requires an exact grant:

```php
// Test/preparation example only. The shipped configuration grants nobody access.
config(['platform.wire.policy_intent_machine_grants' => [
    'notifications' => [
        'platform.policy_intents.acquire' => [$schoolUuid => ['ntf.retention_days']],
        'platform.policy_intents.read' => [$schoolUuid => ['ntf.retention_days']],
    ],
]]);
```

Each level is explicit: authenticated caller, full operation name, exact school,
exact policy. Wildcards, inventory/ACK grants and an acquire grant alone confer
no read authority. Current acquire grants are checked before command replay and
again in the atomic Wire phase. Read grants are checked on every read.

Acquire payload is `{policy_key, batch_hash}`. The command envelope's
`operation_id` is the immutable intent operation UUID, retained beyond Wire's
command receipt cache. `batch_hash` is a lowercase SHA-256 digest of one immutable
batch; Platform binds this digest but cannot verify the consumer's batch contents.
The existing owner intent resolves a finite authoritative policy, durably stores
its guards and prevents conflicting owner policy writes. Caller service is stored
immutably beside the school, policy and digest; legacy intents retain a NULL
caller and cannot be adopted remotely. Neither the digest nor custody proves
tenant existence, batch eligibility or permission to execute deletion.

Acquire commits independently in Wire's preparation hook, before the atomic
command response transaction. A lost response or failed response transaction
leaves custody in flight. Retry the same operation, school, caller, policy and
digest. A conflicting retained Wire receipt or same-school intent identity is
rejected with 409. Other owner failures remain unavailable; a global operation
UUID collision in a different school also cannot create or disclose another
intent. Do not switch operation IDs to recover an uncertain result.

Read payload is `{intent_operation_id, policy_key, batch_hash}`. Its envelope uses
a separate transport operation UUID. It returns the current durable record only
when the authenticated caller and all identity fields match. Missing/mismatched
records return 404, without record data. Reads never acquire custody.

Responses contain intent operation ID, school, caller, policy, digest, captured
retention days, status and optional stored completion receipt hash. They omit
internal policy guards and ancestry. The outer Wire `status: done` means the
protocol request succeeded. The nested intent status describes policy custody.
Acquire may replay its original cached response, including `in_flight` after an
owner-local terminal transition; use read for current state. After cache expiry,
acquire still uses the durable original identity and cannot restart a terminal
intent.

## Completion and activation gap

No authentic durable provider/owner receipt resolver exists at this boundary.
The existing owner-local `PolicyDestructiveIntents::complete` accepts a caller of
that internal PHP method's outcome and hash; it is not proof verification and is
not exposed by these handlers. A client-supplied hash, outcome, timeout,
cancellation request, elapsed time or read result must never release custody.
Completion fields in acquire/read payloads are rejected, and the completion path
is absent. No automatic expiration or recovery release is added.

A safe remote lifecycle still needs an authenticated receipt issuer/resolver
independent of the requesting consumer, durable receipts tied to this exact
caller/school/policy/operation/batch identity, and a verified terminal outcome
(completed or confirmed non-execution) with retry and ambiguity semantics. It also
needs an authoritative owner census and batch/execution eligibility evidence;
the stored policy ancestry and an ACK school list do not establish these facts.
Until those exist, this protocol is useful only for custody preparation and
inspection, with unresolved intents continuing to block policy changes.

Notifications and Files now have prepared, unbound consumer-local `PolicyIntents`
ports and `HttpPolicyIntents` adapters. Each exposes only acquire/read for its
fixed caller and policy: `notifications` / `ntf.retention_days`, and `files` /
`privacy.att_retention_days`. Neither accepts an arbitrary policy, actor, scope
or completion assertion. The consumer must persist the exact canonical school,
intent operation UUID and immutable batch digest before the first acquire and
reuse that identity after an unavailable or unknown result. The adapter does not
prove the digest's batch contents or persist the consumer's execution state.

Acquire uses the supplied intent UUID; read uses a fresh transport UUID with the
original intent UUID in its payload. Both construct exact machine school scope
owned by Platform and validate every response identity field. Missing owner
credentials, pending/error replies, incomplete or foreign records and inconsistent
status/receipt fields fail closed. No cached record or unscoped fallback is used.
Terminal fields remain observations rather than verified provider evidence.
These adapters are deliberately not registered in service providers or activated
as runtime capabilities. No destructive binding, production credential/grant,
scheduler, provider call, cross-service database access, deletion or legacy cutover
is added. Owner operation ports, service consumes and generated OpenAPI consumer
metadata declare both prepared adapters; these declarations do not bind a port,
grant a credential or make a runtime capability available. Calls and unavailable
errors name the exact owner operations `platform.policy_intents.acquire` and
`platform.policy_intents.read`; the operation schemas and wire semantics remain
unchanged.
