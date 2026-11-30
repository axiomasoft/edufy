# Owner-local transport carriers

The fence migration requires an empty `carrier_intents` table before schema
rollback. Every saved state retains custody or idempotency evidence, so a
nonempty carrier stops rollback before DDL. Empty carriers support the normal
down/up cycle. Transactional carrier locks fence ingress before the empty check.
Real migration tests exercise all five states, the empty control and a racing
insert over a separate PostgreSQL connection on the owning disposable schema.

Apply `2026_11_30_000200_add_intent_claim_leases.php` before deploying the
updated `IntentWorker`. Each claim increments `attempt_count` and records a
fresh `claim_token` and a deadline in `submitting_lease_until`. The worker
sets `updated_at` on each state change. By default, `run($external)` claims
one pending row (`DEFAULT_LIMIT = 1`) for 60 seconds (`DEFAULT_LEASE_SECONDS = 60`).
Both the limit and the lease duration can be passed to `run()`.

The external call runs after the claim transaction commits. The worker counts
a confirmation only while it holds the matching token and the lease is live.
A callback exception moves the matching claim to `uncertain`. Each run first
calls `recoverExpired()`, which moves expired and legacy undated `submitting`
rows to `uncertain` and returns the number recovered. Both completion and
recovery clear the token and deadline. An external effect may already have
succeeded, so reconcile `uncertain` rows by `idempotency_key` before any retry.

`carrier_outbox` is a technical queue across the scopes of one owning service.
Its `origin_scope_type/id` retain the explicit producer context separately from
the event payload. OutboxWriter, transactional audit and the existing Files K2
writer record it in the owner transaction. These columns do not grant business
read/write authority or change the tenant SQL guard.

The synthetic `owner.audit.recorded` rows made by transactional local audit have
no concrete authenticated producer alias. Relay retains them in the local outbox
as `dead` with `producer_identity_unavailable`, without publication, `relayed_at`
or delivery completion. Their local `carrier_audit` records remain intact. This
prevents an unpublishable marker from rolling back the same batch's real domain
publications. It does not grant an `owner` alias, rename the marker or invent its
remote consumers/recovery protocol. Other SQL `42501` errors still propagate.

School registers `schoolorg.school.creation_audited` for `admin.school.create`.
The transaction writes the school, its local audit record and this concrete event.
Platform's `platform.audit.project` subscriber projects it once per event ID.
Older quarantined markers retain their original evidence.

The current 13-argument integration append declares platform explicitly; the
5/12-argument APIs remain available. Relay resolves school/platform from the committed
origin, independently of its worker context. A missing, invalid or unsupported
origin is retained as a dead letter with `origin_scope_unavailable`; no origin is
inferred from payload, actor or worker. Existing rows are not backfilled. Replay
cannot bypass origin validation. Unpublished scoped rows prevent rolling back
the additive scope columns.

Already published ambiguous null-school events stay quarantined at
`integration.lockdelivery`, before either current or N-1 receivers can see them.
A duplicate cannot upgrade their provenance. Old nonnull-school publications
remain usable. The original payload and publication remain retained.

This fix does not reconstruct legacy origins or introduce an integration
protocol for other scope types. Local SQL-binding tests are technical boundary witnesses. The
clean-install gate additionally checks writer → real integration functions →
fenced receiver under `ai_runtime`, with a fixture handler, actual inbox and
school/platform context, actual legacy quarantines, duplicate provenance and
5/12-argument compatibility. Neither check establishes business notification delivery.

Policy snapshot invalidation retains the existing `PolicySnapshotInvalidator` name (the plan's
`Settings/SnapshotChangedHandler` responsibility). Each declared consumer of
`platform.settings.snapshot_changed` imports its envelope metadata and registers the stable
`<service>.policy_snapshot_invalidator` key. The foreign Platform event class is metadata only;
consumer images do not load Platform code and cannot publish imported events. Platform lists
the individual service recipients, without treating their handlers as local classes. The local
inbox and the integration consumer registration use the same service-owned key.

New writes emit schema version 2 so an existing pinned v1 catalog cannot retain the old
single Platform recipient for new changes. The v1 definition and its original local handler
remain available for pending legacy deliveries. The upgrade migration expires existing local
cache rows while preserving their values, floors, versions and strict-key metadata. It never
rewrites the integration catalog or historical publication recipients.

For the P4.11 School facts and Government jurisdiction rollout, an operator can
reconcile an existing pinned catalog explicitly. Install the narrow function by
the normal `tools/bin/db provision` step; provisioning never reconciles data.
Use the producer's maintenance credential (`EDUFY_DB_PASSWORD_SCHOOL_MAINTENANCE`
or `EDUFY_DB_PASSWORD_GOVERNMENT_MAINTENANCE`) and the explicit `EDUFY_DB_*` target.
The command does not need admin credentials. Preview each exact producer/name/version:

```sh
php tools/bin/db reconcile-recipients school analytics analytics.school_facts.published 1 government.school_fact_inputs
php tools/bin/db reconcile-recipients government gov gov.school.jurisdiction_changed 1 school.jurisdiction_projection
```

For the Commerce enrollment, billing profile and jurisdiction revocations, preview
the following additions to existing v1 catalogs after provisioning:

```sh
php tools/bin/db reconcile-recipients school contingent contingent.school_enrollment.closed 1 commerce.tariffler_authority
php tools/bin/db reconcile-recipients school school school.billing_profile.changed 1 commerce.tariffler_authority
php tools/bin/db reconcile-recipients government gov gov.school.jurisdiction_changed 1 commerce.tariffler_authority
```

The default is dry-run; `--dry-run` is also accepted. Inspect the JSON `missing`,
`recipients_before` and `tombstoned` lists, then repeat the intended command with
`--apply`. Only supplied, allowlisted keys can be added. The jurisdiction allowlist
also permits `gov.recalculate_ministry_stats`; it is added only if explicitly
requested. Other events, versions, producer aliases and recipients are refused.
Adding to an inactive catalog is refused. An absent catalog reports
`catalog_exists: false` and stays absent: the first normal append pins the deployed
registry. Provisioning and relay never invoke reconciliation automatically.

The function authenticates the actual maintenance LOGIN against the producer and
event prefix. Runtime and migrator roles cannot execute it, and one service's
maintenance role cannot change the other's catalog. Catalog changes take a row lock
and commit atomically, preserving all existing recipients, pin metadata and
tombstones. Tombstoned keys are reported and skipped, including keys absent from the
recipient array. Repeated apply is idempotent. Only subsequent new publications
use added recipients; historical publications and deliveries (including completed
ones) retain their original custody. Historical recovery needs a separate owner
decision; this command supplies no backfill or invented delivery evidence.

`tools/tests/recipient-reconciliation.sh` provides a focused SQL/CLI proof on a
run-owned disposable PostgreSQL cluster, without owner app migrations or full suites.
