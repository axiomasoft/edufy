# Storage and isolation

Domain owners share a PostgreSQL 16 database. Each owner has its own schema. The service manifest's `db.schema` is the lookup key. For example, `school` uses `school`, `public` uses `public_portal`, and both BFFs declare a null schema.

## Find the owner of a table

Use `architecture/manifests/data-ownership.json` to locate an object by name. Its entry identifies the owner service, module when applicable, schema, and migration or package responsible for creating it. A legacy prefix can be misleading. In particular, School's Contingent module owns school enrollment tables with an `idt_` prefix. For the installed state of a disposable database, use `tools/bin/db catalog` and `tools/bin/db verify` in the guarded tools environment.

## Roles

| Role | Privileges and purpose |
| --- | --- |
| Schema owner | A no-login role owns the schema and its objects. |
| Migrator | A release login assumes the owner role for schema migrations. |
| Maintenance | A separate login assumes the owner role for approved maintenance and partition work. |
| Runtime | An application login has access to its own data and explicitly granted functions. Its connection cap follows the service resource budget. |
| Integration owner | A no-login role owns transport tables and lease functions in the integration schema. Runtime callers receive narrow function grants. |

`tools/bin/db` provisions these roles and verifies both intended grants and forbidden access. The runtime database layer also checks tenant-scoped access. Identifying a service's schema answers which service can access data. Its tenant context and object-level authorization determine which records a particular action can use.

## Two cross-owner SQL capabilities

Most cross-service requests use the wire protocol. Two narrowly granted functions participate in transactions that require a stable reference or atomic binding across schemas.

| Capability | Contract |
| --- | --- |
| K1 | `identity.assert_canonical_reference_v1(uuid)` verifies an allowlisted caller's reference against the canonical Identity account and locks the canonical account row with `FOR SHARE` for the transaction. |
| K2 | `files.commit_binding_v1(uuid, integer)` commits a prepared Files binding at the expected revision. School and Government runtime roles can execute it. Files checks the prepared operation against the caller, actor, object, scope and request hash. Content has no K2 grant. |

These grants explain a deployment constraint. Both functions need the participating schemas in the same database. A move to separate databases would require a replacement protocol preserving reference consistency and prepared-binding atomicity. For ordinary foreign data, use the owning service's [HTTP operations](../integration/http.md) or consume its [events](../integration/events.md).
