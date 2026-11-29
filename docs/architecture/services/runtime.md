# Application runtime

Each service boots through its own `apps/<service>/bootstrap/app.php`. The composition root calls `Edufy\Runtime\Service::configure` with the service ID. The service's Composer lock controls its dependency graph. The explicit list in `bootstrap/providers.php` registers shared infrastructure, admitted third-party providers and owner modules.

## Shared packages

| Package directory | What the application receives |
| --- | --- |
| `packages/kernel` | In-process primitives for tenant context, state machines, settings, lifecycle, events and audit. |
| `packages/runtime` | Laravel bootstrap, service identity, capability handling, HTTP health and readiness, logging and database guards. |
| `packages/wire` | Schema validation, authenticated client/server transport, result handling, idempotency interfaces and contract doubles. |
| `packages/outbox` | Owner-local outbox, inbox and audit records, relay, delivery fencing, intents and policy snapshots. |
| `packages/testing` | Module and service harnesses and guarded fixtures used by test suites. |

Module business rules live under `modules/<service>/<Module>/src`. A new shared rule that decides whether a student can enroll belongs to the enrollment owner. The kernel supplies the primitives that owner uses to enforce it.

## Processes and health

The `processes` field in each service manifest lists its roles and queue names. An owner may run HTTP, worker, scheduler and console roles against the same service image. The BFF manifests declare HTTP and console. `architecture/manifests/resource-budgets.json` supplies process limits and deadlines. Production Compose sets each schema owner’s PHP-FPM worker limit from its HTTP allocation so parallel requests share the available PostgreSQL connections.

Every application exposes `GET /up` for liveness and `GET /ready` for service-local readiness. For a service with a schema, readiness checks database access and evaluates backlog age and dead rows when the outbox is present. A failed check returns HTTP 503. For a schema-less BFF, readiness checks the process. Downstream authorization or provider availability needs a separate operation-level check.

## Capability boundaries

The runtime consults `architecture/manifests/capabilities.json`. For example, the school queue delivery entry records an unavailable capability even though the service manifest declares a worker. A caller must handle the refusal. Some consumer ports have an explicit unavailable adapter because the foreign protocol has yet to be implemented. The contract checks validate the approved inventory in `architecture/manifests/unavailable-capabilities.json`.
