# Wire contracts

Owner-controlled contracts between services; see the [HTTP operations](../docs/architecture/integration/http.md) and [wire implementation](../packages/wire/README.md). Inside a service
modules use local PHP ports; between services only these contracts, events, or the explicit K1/K2 SQL exceptions.

```
contracts/
  _shared/                         command/success/error/event envelopes, scope, money, errors.json (codes → HTTP/outcome/retryable)
  <owner>/http/v1/operations.json  id, POST /internal/v1/<resource>/<operation>, kind, idempotent, timeout_class,
                                   idempotency_retention_days, request/response schema files, implemented_in, consumer ports, examples
  <owner>/http/v1/*.schema.json    JSON Schema 2020-12 (request = _shared/command + payload; response = _shared/success + data)
  <owner>/events/<name>/v<N>.schema.json   E1 envelope + typed payload (from the owner's events-registry payload_fields)
```

* `$id` base is `https://contracts.edufy.internal/`; `Edufy\Wire\Contracts\SchemaValidator` maps it to this directory.
* `status: draft` — the shape comes from the existing consumer ports/DTOs or the original minimal catalog;
  the owner fixes semantics and binds the endpoint in `implemented_in` with a producer test. An implementation obligation is not an availability claim.
* `apps/<s>/service.json` `provides` must equal the owner's operations/events; `consumes` must be provided by the owner.
* For each operation's `ports[]`, `consumer_service` must exist and `consumer_module` must belong to that service.
  The module's `composer.json` production PSR-4 map must resolve `port` to an interface declaring `method` and,
  when present, `unavailable_adapter` to an existing file. No module code is loaded during this check.
* D15: every `Infrastructure/Unavailable/*.php` file must be referenced by an existing operation's
  `ports[].unavailable_adapter` or one of the exactly eight owner-approved D20 records in
  [unavailable-capabilities.json](../architecture/manifests/unavailable-capabilities.json).
  Its [schema](../architecture/schemas/unavailable-capabilities.schema.json) freezes the approved identities;
  the check verifies consumer/module/owner, PSR-4 interface and methods (including inherited methods), adapter
  implementation, active provider binding and the original `CapabilityUnavailable` refusal before IO.
  Unknown, duplicate, stale, altered or operation-overlapping entries and all other orphan files fail the gate,
  regardless of throw syntax. `unavailable_no_protocol` means pending, never an operation or implemented capability.
  Client calls must still name operations declared in `consumes.http`. Migration snapshots are archived;
  no manual ledger markings are required. Absent `ports` means an empty list; explicit `null` is invalid.
* Gates: `php tools/bin/contracts check` (schemas, examples, provides/consumes, consumer ports, client calls),
  `php tools/bin/contracts export --check` (generated OpenAPI/AsyncAPI drift),
  `php tools/bin/contracts doubles` (every op × success/reject/unavailable/timeout/stale/duplicate over HTTP),
  `bash tools/tests/contracts-negatives.sh`, `php tools/tests/unavailable-capabilities.php`; CI job `contracts`.
* Images carry `_shared`, the service's own contract and the contracts of the owners it consumes (tools/bin/image).
* A new major version goes to `http/v<N+1>/`; `v<N>` stays until the compatibility window closes (D3).

`php tools/bin/contracts export --write` derives `contracts/<owner>/http/v1/openapi.generated.json` (OpenAPI 3.1)
and, for owners with event schemas, `contracts/<owner>/events/asyncapi.generated.json` (AsyncAPI 3.0).
Operations, success status codes and schema references come from `operations.json`; event names and versions come
from the E1 schemas. HTTP `x-edufy-consumers` lists unique `consumer_service/consumer_module` pairs from `ports[]`;
the AsyncAPI channel extension lists services declaring the event in `service.json` → `consumes.events`.
AsyncAPI messages reference the full event schema through a draft-2020-12
[Multi Format Schema Object](https://www.asyncapi.com/docs/reference/specification/v3.0.0#multiFormatSchemaObject).
Generated JSON has recursively sorted object keys, sorted consumer lists and a final newline. `--check` is read-only
and rejects missing, changed or obsolete generated documents; `--write` also removes obsolete documents.
Services without contracts (including `admin`) receive no documents. Export needs no Composer dependencies and
never rewrites the owner-controlled sources. Regenerate after changing contracts or event consumption metadata.

<a id="compatibility-a52"></a>

## Compatibility

`php tools/bin/contracts compat --base-dir=<N-1 copy>` (CI: `git archive <impact base> contracts`) fails on any change that
breaks a consumer or owner one release apart: a removed operation/event, changed path/method/kind/status code, a request
that no longer accepts what N−1 sent (new required field, removed property, narrowed type/enum/bound, changed pattern/
format/$ref) or a response/event that emits something N−1 does not accept (dropped required field, new property in a closed
object, widened type/enum). N−1 request examples are validated against N and N response examples against N−1. A draft
operation may break only when its owner lists it in `operations.json` → `"breaking_changes": [{"operation": "<operation>", "reason": "<reason>",
"change_id": "draft-compatibility:<operation>"}]` (reviewed in the diff). Released operations normally require `v<N+1>`.

The one-time pre-launch [ADR-007 cutover](_cutover/adr-007.json) is the explicit exception for retiring draft or active
operations, moving/removing event schemas, and removing the `academy`/`learning` contract owners. Every JSON file in
`_cutover/` must satisfy [cutover.schema.json](../architecture/schemas/cutover.schema.json):

```json
{
  "adr": "docs/architecture/decisions/service-cells.md",
  "owners_removed": [],
  "operations": [],
  "events": []
}
```

Add each removal in the same commit: `operations[]` entries have `operation`, `replacement` (an existing operation ID
or `null`) and a nonblank `reason`; `events[]` entries have `from`, `to` (an existing owner-relative event schema path
or `null`) and `reason`. An owner removal also needs entries for every removed operation and event. Other owners cannot
be retired through this registry. Existing `breaking_changes` draft waivers keep their previous behavior.

`contracts check` rejects entries whose operation, source event, or owner directory still exists, missing replacements
or event targets, duplicate identities (including across files), invalid registry shapes, and an ADR that is missing
or does not mention `contracts/_cutover/adr-007.json`. `_cutover` is metadata, not a service.
`contracts compat` applies a cutover waiver only to the listed identity. For a moved event, canonical JSON must match
the old file after excluding its location `$id`, the envelope's `properties.producer.const`, and example envelope
`producer` values. Object key order does not matter; payloads, other constraints, examples and array order must match.
Unlisted removals and all other compatibility checks remain enforced.

## Provenance

Historically, 215 draft operations and 43 event schemas were generated once at base `e9de9952` by a scratch script from
(a) reflection of the consumer ports implemented by `Infrastructure/Unavailable/*` adapters, (b) the original minimal
catalog and (c) the owners' `events-registry.json` payload fields. The generator is intentionally **not** committed
(historical decision A5.1-12): these files are now the owner-edited source of truth and every gate (check, compat,
doubles) verifies the committed files; regenerating would overwrite owner edits, and its inputs (Unavailable adapters)
disappear as owners bind real endpoints.

## Authorization and outcomes

Each caller→owner pair uses a separate service bearer of at least 32 bytes, kept in secret environment/store configuration. Production requires HTTPS and refuses test/fake credentials. Service authentication does not confer user, object, tenant, consent or financial authority. The owning handler checks the current canonical principal and permission, including permission to receive a stored result on replay. Credentials are ephemeral; durable command bindings and outcomes contain no credential.

### Student material passage

`content.passages.read` is an additive query at `POST /internal/v1/passages/read`, consumed by
AiCore's `MaterialPassageReader`. Its scope is `school/content/<school-id>/passages.read`;
payload purpose is `lesson.read`. The payload names actor, learner, class, topic, entry,
section index and requested material revision. The authenticated service must be `ai` and
the actor must be the learner, with a current Identity credential for audience `ai`.
The proof is issued by the existing `identity.principals.exchange` from a current Identity
login session, with audience `ai` and without `school_id` or `permissions`. Content validates
that unscoped proof without requesting new scoped AI grants. It separately resolves
canonical identity, age, active school/class and current enrollment from
their owners twice, refusing a changed audience observation. A service bearer or a supplied
class/topic ID does not supply these facts.

Only an effective published entry in the current KB inheritance scope can supply text.
Content checks its exact publication basis, durable withdrawal and current source legal
clearance. External IO finishes before the final owner-local repeatable-read, read-only SQL
transaction. A version-1 `student_safe` section must contain nonblank valid UTF-8 text of
at most 4096 bytes; oversized text is refused without truncation. Private/unknown sections
never become passages. The response carries source, version, material revision, publication
basis, original section index, text hash, observation time and the actor/school/class/purpose
binding. `audience_proof` identifies observed facts for comparison; it is not a reusable grant.

`available` contains the passage. `missing`, `unpublished`, `withdrawn`, `stale`, `denied` and
`empty` always contain `passage: null`. Authentication failures and owner outages remain wire
errors. The AiCore client verifies returned content/audience bindings and the byte limit;
it does not cache a positive result, retry automatically or substitute another content port.

The route defaults off (`CONTENT_MATERIAL_READ_ENABLED`). Activation requires an `ai` service
credential granted this operation in `content.wire.credentials`, configured
`CONTENT_IDENTITY_URL/CREDENTIAL`, `CONTENT_SCHOOL_URL/CREDENTIAL` and
`CONTENT_PLATFORM_URL/CREDENTIAL` with their required operation grants, plus the existing KB
component capability approvals. AiCore needs `AI_CONTENT_URL/CREDENTIAL` and an explicit
`CallContext` supplied through `makeWith(MaterialPassageReader::class, ['context' => $context])`.
That context carries the school/content scope and current actor credential. Missing context
or configuration refuses before HTTP. The required service grants are:

| Caller → owner | Operations |
|---|---|
| AiCore → Content | `content.passages.read` |
| Content → Identity | `identity.principals.validate`, `identity.principal.resolve` |
| Content → School | `school.actor_context.resolve`, `school.enrollment.verify`, `school.structure.read` |
| Content → Platform | `platform.scope_level_registry.active_levels_for` |

`KbPassageHostTest` exercises the installed AiCore binding through actual Content, Identity,
School and Platform HTTP apps on guarded PostgreSQL16 with separate runtime LOGINs.
Only run-owned KB capability approvals, publication prescreen and the remote Moderation
revocation event are fixtures. Withdrawal uses the real fenced relay and committed local
custody, without constructing outbound publication clients. Identity issuance uses its actual
session/exchange handler; browser cookie/CSRF relay and a model call are outside this test.
Lesson Pack/timetable selection and the student dialogue remain N2.1 work; this query does
not activate them or replace the legacy `SessionKnowledgePort` binding.

A command keeps one operation ID and immutable input binding across retries. Another actor or changed input cannot adopt it. The owner registry commits the outcome with its local domain effect, audit and outbox. Owner IO/preparation happens before SQL locks; a network handler must not be wrapped in a registry transaction. Local rollback does not undo another owner commit. Missing providers and unknown authority fail closed.

When another transaction holds the command lock, the owner returns HTTP 409
`conflict` with reason `command_in_progress`, `retryable=true`, `outcome=unknown` and `Retry-After: 1`.
The owner never records this reply in `*_wire_commands`. WireClient exposes the delay
without retrying. Reuse the same operation ID. During reader-first rollout set
`WIRE_IDEMPOTENCY_FAIL_FAST=0` to keep blocking locks, then unset it.

Connect failure is not_applied; a timeout or lost/malformed reply is unknown. The client does not retry automatically. Reconcile the same operation before repeating an effect; unknown does not release custody or authorize a new operation. The [error catalogue](_shared/errors.json) defines HTTP/outcome/retryability; client-only errors are never asserted as an owner response.

E1 events carry the owner-declared versioned envelope and typed payload. The owner domain change, audit and outbox commit together; delivery follows commit and consumers deduplicate in their inbox. K1 canonical Identity references and K2 prepared Files bindings are the explicit narrow SQL exceptions in [ADR-006](../docs/architecture/decisions/service-applications.md); neither grants general foreign-table access. Schemas and contract doubles prove shape/mapping, not producer availability or business authorization.

### Notification category ownership (P4.7)

`notifications:catalog:sync` prepares the category projection; `crisis` retains owner
`ai/AiCore` (`owner_module=aicore`) and its mandatory floor. Catalog ownership governs
new `notifications.intents.submit` admission: an existing configured
School bearer with explicit submit permission must still admit **new** school/crisis
intents, as well as replay and deliver them. Keeping only old stored replays is a
breaking change. The caller comes from the bearer credential, never the payload or
the school's scope ID. Missing/unknown bearers return 401; a credential without the
operation grant returns 403 before authorization or intent writes.

The category owner may declare optional `additional_intent_producers: [service, ...]`
on its category in the immutable release catalog. Omission or `[]` permits only
the owner. Entries are exact service IDs with their own release catalog; wildcards,
duplicates, owner repetition and unknown services are rejected before sync writes.
Only `ai` declares an additional grant today: `crisis` permits `school`, preserving
the historical HTTP route. School cannot grant itself access by declaring the
same category in its own catalog: duplicate category keys are rejected.
The grant supplements bearer authentication and the explicit operation permission;
scope IDs and payload fields never establish producer identity. It grants neither
category ownership nor event emission rights, and does not change audience or
delivery authorization. Owner/module, active projection and mandatory floor remain
required. `EmitterOwnershipTest` covers admission/denial and
`ExternalIntentTest::test_mandatory_crisis_delivers_immediately_with_disabled_preferences_and_daily_digest_policy`
proves new admission, floor delivery and replay through the production handler.

`EmitterOwnership` guards live HTTP admission and native/generic event routing.
For consumer-local envelope classes (`owner_module=Notifications`), the trusted
registry must name a single actual emitter; transport producer authentication is
still required. The additional HTTP grant never participates in event ownership.
Legacy registrars, consumer CategoryRegistry ports, `notifications.category_registry.*`
and `platform.module_catalog.modules` are retired. Release sync must succeed after
migrations and before switching HTTP/workers to the new image; runtime never loads
foreign producer code or registers categories. Historical stored outcomes retain
replay semantics, and delivery of accepted intents is not re-admitted.

### Tenant inventory (P4.6)

`platform.tenants.read` accepts `scope_type: school|ministry`, `after_id: uuid|null`, and `limit: 1..1000`.
It routes one page to `school.tenants.read` (SchoolOrg `org_schools`) or
`government.tenants.read` (Government `org_ministries`). Owners read only their own `id,is_active`;
Platform returns `{tenants: [{id, state}], next_after_id}` where **state is the owner's boolean is_active**,
including false. No inferred lifecycle state, projection, cross-schema query or acknowledgement fallback exists.
Owners order UUID `id ASC`, select `id > after_id`, fetch `limit+1`, and return at most `limit` rows.
`next_after_id` is the last returned UUID only when another row exists, otherwise null. A cursor need not name an
existing row. Pages are current owner facts; concurrent changes can affect later pages.

These are machine-only queries: `actor_credential` must be null, scope must be
`{type: platform, owner: <receiving service>, id: null, purpose: tenants.read}`. Besides the existing per-pair bearer
and operation allowlist, every receiver requires explicit `wire.tenant_directory_machine_grants` configuration
(empty by default). On Platform it maps caller service to allowed scope types, for example `ai => [school]`;
on SchoolOrg `platform => [school]`, on Government `platform => [ministry]`. Owner queries accept only the
authenticated platform service, even if another caller has both a bearer and a configured grant. These grants
authorize organisation root inventory only, never school records, ministry membership or user authority.

Platform uses `PLATFORM_SCHOOL_URL`/`PLATFORM_SCHOOL_CREDENTIAL` and
`PLATFORM_GOVERNMENT_URL`/`PLATFORM_GOVERNMENT_CREDENTIAL`; normal OwnerEndpoint HTTPS and credential checks apply.
Missing endpoint/grant, denied owner, unavailable DB, timeout, malformed reply or invalid/nonadvancing page fails
closed (403 for authority denial, 503 for upstream failure), without partial success or automatic retries.
Owner handlers are leaf local SELECTs with no callbacks to Platform settings/auth or another owner.
Platform rejects calls whose selected owner equals the caller (`school -> platform -> school`,
`government -> platform -> government`), preserving the request-cycle prohibition in `audits/arch.md`.
This additive API does not migrate lifecycle cleanup onto synchronous HTTP. Existing directory consumers and
retirement remain a separate P4.6 integration obligation; school-local traversal stays local.
