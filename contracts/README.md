# Wire contracts (A5.1)

Owner-controlled contracts between services (grok/wire.md, docs/03_Dev/Service_Monorepo_Standard.md). Inside a service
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
* `status: draft` — the shape comes from the existing consumer ports/DTOs (A5.1 reflection) or the wire.md minimal catalog;
  the owner fixes semantics and binds the endpoint in `implemented_in` (B/C iteration) with a producer test.
* `apps/<s>/service.json` `provides` must equal the owner's operations/events; `consumes` must be provided by the owner.
* Every cross-service ledger link is marked in `architecture/ledger/hybrid-progress.json` → `runtime_links.a5_1`
  (api | event | K1 | K2 | removed | blocked) and every consumer `CapabilityUnavailable` operation in `a5_1.ports`.
* Gates: `php tools/bin/contracts check` (schemas, examples, provides/consumes, ledger marking, client calls),
  `php tools/bin/contracts doubles` (every op × success/reject/unavailable/timeout/stale/duplicate over HTTP),
  `bash tools/tests/contracts-negatives.sh`; CI job `contracts`.
* Images carry `_shared`, the service's own contract and the contracts of the owners it consumes (tools/bin/image).
* A new major version goes to `http/v<N+1>/`; `v<N>` stays until the compatibility window closes (D3).

## Compatibility (A5.2)

`php tools/bin/contracts compat --base-dir=<N-1 copy>` (CI: `git archive <impact base> contracts`) fails on any change that
breaks a consumer or owner one release apart: a removed operation/event, changed path/method/kind/status code, a request
that no longer accepts what N−1 sent (new required field, removed property, narrowed type/enum/bound, changed pattern/
format/$ref) or a response/event that emits something N−1 does not accept (dropped required field, new property in a closed
object, widened type/enum). N−1 request examples are validated against N and N response examples against N−1. A draft
operation may break only when its owner lists it in `operations.json` → `"breaking_changes": [{"operation", "reason",
"iteration"}]` (reviewed in the diff); a released operation never — publish `v<N+1>` instead.

## Provenance

The 215 draft operations and 43 event schemas were generated once in A5.1 (base e9de9952) by a scratch script from
(a) reflection of the consumer ports implemented by `Infrastructure/Unavailable/*` adapters, (b) the wire.md minimal
catalog and (c) the owners' `events-registry.json` payload fields. The generator is intentionally **not** committed
(decision A5.1-12, resolved in A5.2): these files are now the owner-edited source of truth and every gate (check, compat,
doubles) verifies the committed files; regenerating would overwrite owner edits, and its inputs (Unavailable adapters)
disappear as owners bind real endpoints.
