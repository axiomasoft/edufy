# Wave B — global questions & improvement proposals

Owner guidance (Дмитрий, 2026-10-10): aim for the ideal target — maximally flexible, properly distributed microservices.
Execute the plan as written; record every global problem, design doubt, deviation from the ideal architecture and
proposal for bigger refactors / re-plans here. Nothing below is implemented beyond the plan; the end-of-wave review
(reviewer + owner) decides. Format: context · why it matters · options · recommendation.

## From B1.1 (2026-10-10)

### P-B1.1-1 Subscriptions are declared by the producer (inverted dependency)
- **Context:** `modules/<producer>/*/resources/events-registry.json` lists consumer keys (`notify.route_event`,
  `analytics.digest_project`…). B1.1 compiles the transport catalog from producer registries × consumer
  `service.json consumes.events`, and fails on any mismatch (two gaps were found and fixed: academy did not declare
  `contingent.school_enrollment.closed`; school did not declare `aicore.task.completed`, which had no contract).
- **Why:** a new consumer must edit the producer's repository area; the producer knows its consumers — the opposite of
  independent deployability.
- **Options:** (a) keep both sides and the cross-check (now); (b) move subscriber keys to the consumer
  (`service.json consumes.events: {name: [consumer_key…]}` or the consumer module's registry), producer registry keeps only
  the event schema; (c) derive everything from contracts + consumer declarations.
- **Recommendation:** (b) in B5.1 (when consumers get their inbound pumps); producer registries drop `subscribers`.

### P-B1.1-2 Platform's tenancy allowlist is a cross-service table catalogue
- **Context:** `Platform\…\Inv07TenancyAllowlist` names tables of other services (prose and literals); TableOwnership had
  to strip quoted literals/prose to avoid false positives.
- **Why:** a central catalogue of foreign tables is a hidden coupling; each owner should declare its own tenancy facts.
- **Options:** move per-table tenancy facts into each owner's module (data-ownership.json already has the owner) and let
  the runtime guard read the owner-local declaration; or keep it as documentation only.
- **Recommendation:** owner-local declarations in B4.1 (Platform scope reduction).

### P-B1.1-3 Transport settings are per-service config, not Platform settings
- **Context:** relay tuning (batch, attempts, backoff, claim timeout, DLQ alert) used Platform `SettingsPort`; the chassis
  now reads `config('outbox.*')` with the former canon as defaults (`OutboxSettings`).
- **Why:** a Platform settings call on every relay sweep couples every owner's delivery to Platform availability.
- **Options:** config/env per service (now); Platform-published settings snapshot pushed to services (B4.1).
- **Recommendation:** keep config; if central tuning is wanted, a pushed snapshot, never a synchronous call.

### P-B1.1-4 Services without a scheduler/worker role
- **Context:** `outbox:relay` is scheduled every minute as the backstop and woken after commit by `RelayOutboxJob` on the
  service queue. `public` has no scheduler (relies on the wake-up job only: a lost wake-up waits for the next event);
  `learning` has neither worker nor scheduler (service.json processes: http, console) — its outbox would never be relayed
  once it publishes (today its registry has no externally consumed event).
- **Options:** add worker+scheduler roles to every owner service with an outbox; or a worker-side periodic relay.
- **Recommendation:** add the scheduler role (image roles cost little); decide in the wave-B review.

### P-B1.1-5 audit_log partition maintenance has no process yet
- **Context:** `outbox:audit-partitions` is DDL and runs only with `<s>_maintenance` (`tools/bin/db maintenance`);
  migrations create 2 months. There is no maintenance process role (same gap as A3.2-2 for ai partitions).
- **Recommendation:** one "maintenance" process role per service (its own LOGIN) in D-wave deployment design; until then
  ops runs `db maintenance <s> outbox:audit-partitions` monthly.

### P-B1.1-6 Registry events without contracts (31 of 75)
- **Context:** only events with a cross-service subscriber have contracts (44 incl. aicore.task.completed). Local-only and
  subscriber-less events have none.
- **Recommendation:** contract every event an owner publishes externally; local-only events stay internal — mark them
  `"visibility": "local"` in the registry so the catalog compiler can refuse a remote subscription to them.

### P-B1.1-7 Platform API links re-assigned to B4.1 (decision D-B1.1-2)
- **Context:** 18 content→platform links (13 `settings_port`, 5 `retention_days`) were marked `api:B1.1` in A5.1, but they
  are settings semantics. Re-assigned to B4.1 (ledger reason set). The 2 `event_outbox_reader` links became `removed`
  (content reads its own outbox). `platform.event_outbox_reader.payloads_by_name` is now provided but unconsumed.
- **Recommendation:** confirm the re-assignment; retire the orphan Platform operation in B4.1 with the N/N-1 window.

### P-B1.1-8 The `integration` schema has no versioned DDL
- **Context:** `integration.sql` is applied idempotently (`CREATE … IF NOT EXISTS`, `CREATE OR REPLACE FUNCTION`) by
  provisioning; a table change on an existing installation would silently not apply (B1.1 itself dropped a UNIQUE
  constraint on `int_catalog_versions.digest` before anything was deployed).
- **Recommendation:** numbered migration files for `integration` applied as integration_owner with a version table,
  before the first non-disposable installation (B1.2 or D1).

### P-B1.1-9 Catalog owner hard-coded as `platform_maintenance`
- **Context:** `int_require_catalog_owner()` compares `session_user` to a literal role name.
- **Recommendation:** a provisioning-written `int_catalog_owners` row (like `int_service_roles`) so the catalog owner can
  move without a function change; minor, B1.2.

### P-B1.1-10 Chassis exemption for the technical schema is package-wide
- **Context:** workspace rule W3 now exempts objects with `owner_service: integration` for all chassis packages; only
  `edufy/outbox` should name `int_*`.
- **Recommendation:** narrow W3 to `packages/outbox` for `integration` objects (small rule change, next B iteration).

### P-B1.1-11 Schema-less services and chassis ports (admin BFF)
- **Context:** removing the runtime `Unavailable*` stubs broke the admin container sweep: the chassis `NamedStateMachine`
  (bound in every service, R2) needs `AuditPort`, and admin has no schema, so no owner-local audit. Fixed by a named
  fail-closed `Edufy\Runtime\Audit\SchemalessAuditPort` bound **only** when `db.schema` is null (an owner service without
  edufy/outbox still fails to build the state machine — no fallback; RuntimeTest covers both).
- **Why:** a BFF should not carry a state machine at all; binding chassis ports in services that cannot use them is noise.
- **Options:** (a) keep the named adapter (now); (b) bind `StateMachinePort` only in services with a schema and teach the
  container sweep that chassis classes depending on owner ports are out of scope for schema-less services; (c) split
  `packages/runtime` into `runtime-core` (HTTP/auth/health) and `runtime-data` (SQL guards, state machine).
- **Recommendation:** (c) in C6.2 (Admin BFF) — the BFF should depend only on runtime-core.

### P-B1.1-12 Owner-local outbox/audit rows are unreadable for operations
- **Context:** the image probe showed that even `runPlatform()` raw reads of `domain_event_outbox` under the runtime LOGIN
  are refused by the tenant guard (correct). Only `OutboxReader` (platform-scoped, own outbox) and admin SQL can inspect
  backlog/DLQ.
- **Why:** operators need per-service backlog, oldest-pending age, DLQ size without admin credentials.
- **Options:** per-service `outbox:status` console command (aggregates only, no payload) + metrics endpoint; or a
  maintenance-role view.
- **Recommendation:** `outbox:status` + metrics in B1.2 (it defines DLQ/retry states anyway).

### P-B1.1-13 Content's port `Ports\Platform\EventOutboxReader` is a misnomer
- **Context:** content now reads its own outbox through `OwnEventOutboxReader`; the port namespace still says Platform.
- **Recommendation:** rename the port to `Ports\Outbox\OwnEventOutboxReader` in C4.3 (ContentStudio owner iteration).

### P-B1.1-14 Package pgsql suite uses one admin user
- **Context:** `packages/outbox` pgsql tests install `integration.sql` as the admin user; LOGIN separation is proven only in
  db-clean-install C12 (transport-flow, 27 checks).
- **Recommendation:** acceptable; if C12 is ever made impact-scoped, keep it always-on for `packages/outbox/**`.

### P-B1.1-15 Image build always rebuilds the base and moves `edufy/base:runtime`
- **Context:** `tools/bin/image build` without `--base` rebuilds `docker/php/Dockerfile` target runtime and re-tags
  `edufy/base:runtime` (here to 9ece29ba7204); `--base` accepts only a registry digest, which a local base does not have.
  The owner pin `edufy/base:runtime = bc100dcac3c6` therefore has to be restored by hand after every build.
- **Why:** reproducibility of D3.1 release images; silent base drift between services.
- **Options:** accept `--base=edufy/base@<local image id>` (sha256 id pin); push the base to a registry and pin by digest;
  build base once per CI run and pass its id.
- **Recommendation:** allow a local image-id pin now (small tools change, B1.2 or D3.1); registry digest in D3.1.

### P-B1.1-16 Shared box resources (disk/CPU) make local gates flaky
- **Context:** during B1.1 the shared box hit 100% disk (not caused by Edufy artifacts: docker accounts ~8 GB, the tree
  ~2 GB) and load ~300 from other projects; image builds and test-runner/module-independence runs failed with ENOSPC
  and had to be rerun.
- **Recommendation:** a dedicated build box / CI-only image builds for wave C/D; local gates write to tmpfs where possible.

### P-B1.1-17 Worker queue naming
- **Context:** `queue.connections.database.queue` = service id, worker `--queue=<id>`; outbox wake-up and local delivery
  jobs share the business queue.
- **Why:** a slow business job delays relay; a relay storm delays business jobs.
- **Options:** dedicated `<id>-outbox` queue + worker process; priority list `--queue=<id>-outbox,<id>`.
- **Recommendation:** priority list in B1.2 (no new process role needed).

## Questions and proposals for B1.2 – D4.1 (raised at the end of B1.1, for the end-of-wave review)

### Q-B1.2-1 Who owns retry: the integration schema or each consumer?
- **Context:** B1.1 put delivery leases/attempts in `integration.int_deliveries` (technical schema, SECURITY DEFINER API).
  B1.2 asks for "one retry owner".
- **Options:** (a) integration is the single retry owner (lease, attempts, available_at, DLQ state) and consumers only
  claim/ack/retry; (b) consumers copy deliveries into their own inbox and retry locally.
- **Recommendation:** (a) — one place, fenced by lease token; consumer inbox only for dedup + effect atomicity.

### Q-B1.2-2 Consumer pump process
- **Context:** consumers need a long-running "claim → handle → ack" loop; no service declares it yet.
- **Options:** scheduler-driven `outbox:consume` every minute; a dedicated `consumer` process role; reuse the worker by a
  self-re-dispatching job.
- **Recommendation:** a `consumer` process role in service.json (explicit, scalable separately); decide before B1.2 starts.

### Q-B1.2-3 Cross-database consumer transaction
- **Context:** B1.2 step 2 requires "lock delivery, check fence, write inbox/effect and completion atomically". Delivery rows
  live in `integration`, effects in the consumer schema — same PostgreSQL cluster/database today.
- **Why:** atomicity works only while integration and the consumer share one database. A split into several databases
  (ideal distributed target) breaks it.
- **Options:** keep one database per environment (schemas as boundaries) as an explicit architectural constraint; or design
  completion as idempotent ack after local commit (inbox dedup makes redelivery safe).
- **Recommendation:** ack-after-commit + inbox dedup (works across databases); document "one database" as non-required.

### Q-B1.2-4 Ordering by aggregate revision
- **Context:** events carry no aggregate revision today (envelope: eventId, name, version, occurredAt, schoolId, actor).
- **Options:** add `aggregate_id` + `aggregate_revision` to the envelope (kernel codec, contracts); or per-consumer stale
  checks against own projections.
- **Recommendation:** add both fields to the envelope v2 in B1.2 with N-1 decoding.

### Q-B1.2-5 Replay window vs inbox retention
- **Recommendation:** owner decision on replay window (e.g. 30 days) — inbox retention must be ≥ it; B4.2 enforces it.

### Q-B2.1-1 Identity validation latency
- **Context:** "online validate" per protected operation means a synchronous Identity call on every request.
- **Options:** signed short-lived tokens (JWT/PASETO) with revocation list push; online validate only for sensitive ops.
- **Recommendation:** signed tokens + push revocation; online validate for sensitive commands (owner decision).

### Q-B2.1-2 Where do school roles live?
- **Context:** SchoolMembership/Permission is read by school; Government and Academy have their own scopes.
- **Recommendation:** confirm that each owner keeps its own grants table; Identity only knows accounts/sessions.

### Q-B2.2-1 K1 via SQL function across schemas
- **Context:** `identity.assert_canonical_reference_v1` is a cross-schema SQL call — a synchronous DB coupling to Identity
  inside every referencing transaction; impossible across databases.
- **Options:** keep K1 (strong invariant, single database); replace with merge events + local remap (eventual).
- **Recommendation:** keep K1 for the hybrid, but mark it as the main blocker for a database-per-service split; owner decides
  whether the target is one cluster with schemas (current) or physically separate databases.

### Q-B3-1 Files K2 binding has the same coupling as K1
- **Recommendation:** same decision as Q-B2.2-1; if separate databases are the target, plan a two-phase "reserve/confirm"
  protocol instead of `files.commit_binding_v1` in the caller transaction.

### Q-B3-2 Storage backend
- **Context:** Files storage/scanner are not specified (local disk vs S3, ClamAV).
- **Recommendation:** owner decision before B3.1: S3-compatible + ClamAV container in compose/CI.

### Q-B4.1-1 Settings snapshot distribution
- **Context:** B4.1 needs a local required-policy snapshot in each owner. Transport can be events (B1.1 infrastructure) or a
  pull API.
- **Recommendation:** publish `platform.settings.snapshot_changed` events + pull of the full versioned snapshot by owners.

### Q-B4.1-2 18 api links re-assigned from B1.1 (D-B1.1-2)
- **Decision needed:** confirm the re-assignment of 13 `settings_port` + 5 `retention_days` content→platform links to B4.1.

### Q-B4.1-3 Typed tenancy key
- **Context:** chassis still names "school" (`TenantContext::schoolId`, `TenantSchool*` guards, outbox `school_id`).
- **Options:** rename to TenantKey in B4.1 (large mechanical change touching every module); or keep "school" as the tenant
  name and only add typed scopes.
- **Recommendation:** decide early — every later wave adds code against the current names.

### Q-B4.2-1 AccountRetentionClock / LifecycleSchoolDirectory contract
- **Decision needed:** which owner provides these (Identity vs school) and contract shape (open since A5.1).

### Q-B4.2-2 Maintenance process role
- **Recommendation:** add a `maintenance` process role (own LOGIN) to service.json before B4.2 — needed by ai partitions,
  audit partitions and retention DETACH.

### Q-B5.1-1 Producer-side audience
- **Context:** notifications should not read Journal/Clubs/School; producers must put recipient IDs into intents.
- **Recommendation:** confirm that each producer carries recipients (fat intent) rather than Notifications calling back.

### Q-C-1 Order and size of C iterations
- **Context:** C1.1 alone moves up to 71 pending test files; C4.2 has 82 pending, C1.2 64.
- **Recommendation:** split C1.1/C4.2/C1.2 into two iterations each (ledger moves vs new owner behaviour).

### Q-C-2 31 events without contracts
- **Recommendation:** each C owner iteration contracts its externally consumed events (see P-B1.1-6).

### Q-C-3 Learning has no worker/scheduler
- **Context:** see P-B1.1-4; C3.2 ("honest dev environment") should add worker+scheduler if learning publishes events.

### Q-C-4 Realtime role of community
- **Context:** `community` declares `realtime`, but the image has no realtime server (Chatom adapter pending:C5.2).
- **Decision needed:** Reverb vs Chatom realtime; the role cannot start until C5.2.

### Q-C-5 Private packages (azguard-private) in CI
- **Context:** identity/school/government need `fetch-private` with CHATOM_TOKEN.
- **Recommendation:** keep, but ensure the mirror repo has the secret before C1.x (otherwise isolation jobs fail).

### Q-D-1 One cluster vs database per service (umbrella question)
- **Context:** K1, K2, the integration schema and consumer atomicity all assume one PostgreSQL database.
- **Why:** the owner's stated ideal is "maximally flexible, properly distributed microservices".
- **Options:** (a) one cluster, schema per service, LOGIN isolation (current plan; strong invariants, cheap ops);
  (b) database per service, integration as its own database/service, K1/K2 replaced by sagas/reservations.
- **Recommendation:** keep (a) for the hybrid release, but keep every new mechanism (B1.2+) database-split-tolerant where
  it costs little (ack-after-commit, idempotent effects); schedule (b) as a post-D wave if desired.

### Q-D-2 Integration schema as a service
- **Context:** `integration` is a technical schema with SQL API; a later split would make it a small transport service.
- **Recommendation:** keep the SQL API narrow (append/claim/ack/retry only) so it can be fronted by HTTP/gRPC later.

### Q-D-3 Load budget (D2.2)
- **Context:** every service relays every minute + per-commit wake-ups; with 14 services the scheduler load is small, but
  the integration tables are shared hot tables.
- **Recommendation:** partition `int_deliveries` by consumer or by time before D2.2; measure claim latency.

### Q-D-4 Release images and base pin (D3.1)
- See P-B1.1-15: pin the base by digest; all 15 images from one base per release.

### Q-D-5 Rollout/rollback with catalog versions (D3.2)
- **Context:** catalog versions are append-only; rollback of a producer to an older event schema relies on N-1 decoders.
- **Recommendation:** add a D3.2 check "rollback producer by one release while consumers stay current".
