# Architecture

Edufy runs a set of Laravel applications from one repository. A service owns the data and decisions for a business area. Its modules share a process and a PostgreSQL schema. Services exchange information through owner-controlled HTTP operations and versioned events. The two browser-facing applications have their own bootstrap and hold no domain schema.

## Find the boundary

| Question | Start here |
| --- | --- |
| Which service can change this fact? | [Service ownership](./services/ownership.md) |
| Which code runs in a service image? | [Application runtime](./services/runtime.md) |
| Which operations and events can this service exchange? | [Wire contract catalog](./reference/wire-catalog.md) |
| How do I request an action or read the current result? | [HTTP operations](./integration/http.md) |
| Which application, person and school scope can perform a request? | [Identity and scope](./integration/identity-and-scope.md) |
| How does another service learn about a committed change? | [Event delivery](./integration/events.md) |
| Where can this transaction read or write? | [Storage and isolation](./data/storage.md) |
| Who resolves settings, retention and notification categories? | [Platform catalogs](./data/platform.md) |

## Decisions behind the boundaries

[Service applications](./decisions/service-applications.md) explains the deployment unit. [Service cells](./decisions/service-cells.md) explains how the project groups modules and preserves compatibility. [AI runtime ownership](./decisions/ai-runtime.md) and [school process ownership](./decisions/school-processes.md) apply these rules to workflows spanning several owners.

## Reference

Use the [wire catalog](./reference/wire-catalog.md) to find a request schema or an event consumer. The [service manifest](./reference/service-manifest.md) and [module registry](./reference/module-map.md) describe how to declare a boundary. For package-backed operations, see [package integrations](./reference/integrations.md) and [file transfer and binding](./reference/file-transfer.md).
