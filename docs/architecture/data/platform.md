# Platform catalogs

Platform resolves policy settings and coordinates lifecycle work across owners. Each service retains the business records to which a policy applies. JSON catalogs let the release process assemble a consistent inventory without loading all services' PHP classes into one application.

## Settings and inheritance

Definitions in `modules/platform/Platform/config/settings.php` describe the key, data type, default value, allowed scope levels, constraints, resolution rule and optional minimum. `tools/bin/platform-catalogs` distributes these definitions by owner prefix into `contracts/<service>/platform/v1/settings.json`. Use `php tools/bin/platform-catalogs --check` to check for drift.

For example, School declares `jrn.parent_sees_marks_delay_hours` with a default of zero and a school-level override. The resolver evaluates the definition against the active scope chain and validates its value. Where a key defines a minimum, the resolver also accounts for that floor. Platform emits snapshot change events for consumers maintaining local policy snapshots.

## Lifecycle

Lifecycle catalogs under `contracts/<service>/platform/v1/lifecycle.json` identify models, policy handlers and erasure responsibilities. For example, School lists Journal's statement retention policy and Contingent's handling of historical enrollment records. Platform coordinates requests and acknowledgments. Each owner applies its own policy to the data in its schema. A directory read, such as a page of active and inactive school tenants, establishes inventory only. A cleanup action requires separate authority.

## Notification categories

Producer catalogs in `contracts/<service>/notifications/v1/` declare categories, ownership and delivery floors. Notifications ingests these catalogs and uses its own projection during intent admission. A category can explicitly allow an additional producer. For example, AiCore owns the mandatory crisis category, and the AI catalog permits School to submit crisis intents with its own service credential and operation grant.

## Release order

After owner migrations, the release job uses `tools/bin/release-catalogs` with the immutable Platform or Notifications image. It runs the owner's catalog sync before switching HTTP and workers to that image. This ensures the admission code sees the catalog from the same release.
