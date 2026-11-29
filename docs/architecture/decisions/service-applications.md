# Service applications

ADR-006 establishes a Laravel application per service. Each application owns its Composer dependencies, bootstrap, provider list and tests. Keeping those applications in one repository permits coordinated contract and consumer changes while preserving a deployable boundary.

## Consequences

A developer can boot one service and test an owner module with that service's configuration. A service image packages the owner's application, its installed dependencies and the contracts it needs. Components that enforce settings, event transport or validation across services share small packages under `packages/`.

Cross-service communication introduces explicit failure modes. A request can time out after an owner has committed an effect. An event consumer can lag or receive the same delivery again. The service's wire and outbox protocols preserve operation identity in both cases. [HTTP operations](../integration/http.md) and [event delivery](../integration/events.md) describe the recovery semantics.

ADR-007 defines today's grouping of modules into these applications. See [service cells](./service-cells.md) for the current ownership map and compatibility record.
