# Service cells

ADR-007 groups related modules into owner services. A cell is the unit that deploys an application, holds database privileges and provides wire contracts. Modules within it communicate through local PHP ports and declared package dependencies. This keeps frequently coordinated decisions, such as journal attendance and extracurricular participation, inside the School service while preserving their separate module owners.

## Current grouping

There are 12 owner services and two schema-less BFF applications. Clubs belongs to School and Tutoring belongs to Content. The retired service IDs were `academy` and `learning`. Directory placement, Composer dependencies and service manifests encode the current grouping. The [ownership map](../services/ownership.md) covers all 21 modules.

The architecture preserves the common PostgreSQL database, schema per owner, canonical Identity references, prepared Files bindings and the integration relay. A separate service adds a release unit, credentials and an integration contract. An additional module inside an existing owner can use local calls and the owner's transaction boundary.

## Compatibility record

The pre-launch cutover registry is `contracts/_cutover/adr-007.json`. It records retired owners, operation IDs and transferred event schemas, including replacement targets and reasons. The registry is validated against `architecture/schemas/cutover.schema.json`. A compatibility waiver applies only to the identity named in that record.

Transferring an event preserves its payload, constraints and examples except for the explicitly permitted owner and location changes. New operations and ordinary changes continue through the regular owner contract and compatibility checks. This gives maintainers a traceable explanation when a caller or historical event names a retired owner.
