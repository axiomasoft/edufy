# Wire contracts

Owner-controlled contracts between services; see the [service standard](../docs/03_Dev/Service_Monorepo_Standard.md#9-взаимодействие) and [wire implementation](../packages/wire/README.md). Inside a service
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
* Every cross-service ledger link is marked in `architecture/ledger/hybrid-progress.json` → `runtime_links.current`
  (api | event | K1 | K2 | removed | blocked) and every consumer `CapabilityUnavailable` operation in `runtime_links.current.ports`.
* Gates: `php tools/bin/contracts check` (schemas, examples, provides/consumes, ledger marking, client calls),
  `php tools/bin/contracts doubles` (every op × success/reject/unavailable/timeout/stale/duplicate over HTTP),
  `bash tools/tests/contracts-negatives.sh`; CI job `contracts`.
* Images carry `_shared`, the service's own contract and the contracts of the owners it consumes (tools/bin/image).
* A new major version goes to `http/v<N+1>/`; `v<N>` stays until the compatibility window closes (D3).

<a id="compatibility-a52"></a>

## Compatibility

`php tools/bin/contracts compat --base-dir=<N-1 copy>` (CI: `git archive <impact base> contracts`) fails on any change that
breaks a consumer or owner one release apart: a removed operation/event, changed path/method/kind/status code, a request
that no longer accepts what N−1 sent (new required field, removed property, narrowed type/enum/bound, changed pattern/
format/$ref) or a response/event that emits something N−1 does not accept (dropped required field, new property in a closed
object, widened type/enum). N−1 request examples are validated against N and N response examples against N−1. A draft
operation may break only when its owner lists it in `operations.json` → `"breaking_changes": [{"operation": "<operation>", "reason": "<reason>",
"change_id": "draft-compatibility:<operation>"}]` (reviewed in the diff); a released operation never — publish `v<N+1>` instead.

## Provenance

Historically, 215 draft operations and 43 event schemas were generated once at base `e9de9952` by a scratch script from
(a) reflection of the consumer ports implemented by `Infrastructure/Unavailable/*` adapters, (b) the original minimal
catalog and (c) the owners' `events-registry.json` payload fields. The generator is intentionally **not** committed
(historical decision A5.1-12): these files are now the owner-edited source of truth and every gate (check, compat,
doubles) verifies the committed files; regenerating would overwrite owner edits, and its inputs (Unavailable adapters)
disappear as owners bind real endpoints.

## Authorization and outcomes

Each caller→owner pair uses a separate service bearer of at least 32 bytes, kept in secret environment/store configuration. Production requires HTTPS and refuses test/fake credentials. Service authentication does not confer user, object, tenant, consent or financial authority. The owning handler checks the current canonical principal and permission, including permission to receive a stored result on replay. Credentials are ephemeral; durable command bindings and outcomes contain no credential.

A command keeps one operation ID and immutable input binding across retries. Another actor or changed input cannot adopt it. The owner registry commits the outcome with its local domain effect, audit and outbox. Owner IO/preparation happens before SQL locks; a network handler must not be wrapped in a registry transaction. Local rollback does not undo another owner commit. Missing providers and unknown authority fail closed.

Connect failure is not_applied; a timeout or lost/malformed reply is unknown. The client does not retry automatically. Reconcile the same operation before repeating an effect; unknown does not release custody or authorize a new operation. The [error catalogue](_shared/errors.json) defines HTTP/outcome/retryability; client-only errors are never asserted as an owner response.

E1 events carry the owner-declared versioned envelope and typed payload. The owner domain change, audit and outbox commit together; delivery follows commit and consumers deduplicate in their inbox. K1 canonical Identity references and K2 prepared Files bindings are the explicit narrow SQL exceptions in [ADR-006](../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md); neither grants general foreign-table access. Schemas and contract doubles prove shape/mapping, not producer availability or business authorization.
