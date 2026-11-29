# HTTP operations

A consumer uses an owner operation to obtain a current decision or request a change. For example, the student BFF calls Identity for `identity.principals.validate`, while AiCore can request a learner-bound passage through `content.passages.read`.

## Read an operation

Look up the ID in `contracts/<owner>/http/v1/operations.json`. The entry specifies the method, path, query or command kind, timeout class, idempotency rules, request and response schemas, and applicable consumer ports. Read the request example alongside the owner's registered handler. The matching `service.json` inventories declare the provider and its consumers. `openapi.generated.json` presents the same operations for API tooling.

Requests carry an operation ID, correlation and causation IDs, typed scope, payload and an opaque actor credential when the operation requires one. Scope includes type, owner, ID and purpose. Service credentials identify the calling application. The owner checks its operation grant and the actor's current permission for the requested object and scope. Machine-only operations can require a separately configured machine grant.

## Command replay

A retry uses the original operation ID and input binding. The owner authorizes access to a stored result again before returning it. This allows a renewed credential for the same principal while preventing another principal from receiving the outcome. The contract records the minimum idempotency retention.

The wire package supplies a PostgreSQL registry for atomic owner-local command effects and outcomes. Commerce registers this adapter. Check each mutable owner's binding before relying on durable replay. Prepare external calls before entering the local transaction. A rollback can reverse only the effects in that transaction.

| What the caller observes | How to proceed |
| --- | --- |
| Successful response | Check the returned scope, data and revision required by the operation. |
| Definitive rejection | Use the owner's code and retryability from `contracts/_shared/errors.json`. |
| Failed connection before application | Treat the operation as `not_applied` according to the wire error mapping. |
| Timeout, lost or malformed reply | Preserve the binding and reconcile the original operation. Its outcome is unknown. |

The wire client leaves retry decisions to the caller. For financial or externally visible actions, repeating a request with a fresh operation ID can duplicate the effect.

## Compatibility and evidence

Owner-edited JSON Schema and examples define the wire shape. The exporter derives OpenAPI and AsyncAPI from these sources. The compatibility check compares the current contracts against an earlier checkout, including request and response examples. Breaking released behavior generally needs a new major directory and a compatibility window.

Run the following read-only checks from the workspace root after editing an owner contract. Regenerate stale exports using `php tools/bin/contracts export --write`.

```sh
php tools/bin/contracts check
php tools/bin/contracts export --check
```

For delivery status, inspect the binding, capability switch and owner-host tests for the exact operation. A draft contract or a contract double proves the agreed shape while the producer can still refuse the capability.
