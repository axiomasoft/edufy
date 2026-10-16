# AI run custody — C4.2

Existing run admission gains an optional durable identity. Legacy runs keep empty
identity fields. The same identity and body return the existing task, including a
terminal task; a different body is a conflict. This records AI orchestration and
does not grant user permission or copy Commerce balances.

| Entity | Field | Type | Meaning |
|:---|:---|:---|:---|
| AI task | operation_id | uuid, optional, unique | Stable identity retained across caller recovery |
| AI task | request_hash | string(64), optional | Fingerprint of agent, scope, subject, student, initiator, estimate, input and session correlation |
| AI paid intent | operation_id | uuid, unique, existing | Same durable admission identity when supplied; independently generated for legacy callers |
| AI paid intent | data_ref | string, optional, existing | The request fingerprint for an identified admission |

| Relationship or rule | Meaning |
|:---|:---|
| Task to paid intent | Existing optional task link within AI; free runs have no paid intent |
| Task identity pair | Both fields are present together or both are absent |
| Fingerprint comparison | Map order is insignificant; list order and scalar types remain significant |
| Operation retention | Used identities remain protected during rollback; an unconfirmed reservation is retried with its existing identity |
| Scope and actor | Fingerprint binds supplied context; current owning authorization remains required |

Session closure records its initiator from the trusted creation argument. That
local object binding does not authenticate a user or implement the deferred
cross-owner principal protocol. Legacy null actors are never inferred.

| Session field | Type | Meaning |
|:---|:---|:---|
| initiated_by | uuid, optional, immutable | Saved initiating actor; canonical K1 validation, no foreign FK |
| closure_operation_id | uuid, optional, unique | One retained operation for end or expiry |
| closure_claim_id | uuid, optional | Unique processing attempt fence; stale workers cannot overwrite the current claim |
| closure_state | enum | none, pending, queued, operator_needed, finalized |
| closure_snapshot | object, optional, immutable once recorded | Student/school/actor, context refs, terminal status, counters and fixed media cost |
| closure_request | object, optional, immutable after first write | Prepared complete run request; worker persists it before admission |
| closure_finalized_at | timestamp, optional, immutable once recorded | Once-only local effects marker |
| closure_attempts / closure_retry_at / closure_error | integer / timestamp / string, optional | Bounded worker recovery bookkeeping |

The FSM transaction saves terminal status and local closure facts together. It
performs no run admission, paid IO, task output read or profile update. Unknown
legacy actors and preexisting unbound task links retain operator work. Used
custody blocks schema rollback; unresolved closure blocks session deletion. The
existing task FK also cannot null a retained task link. Captured end time fixes
cost across recovery. The explicit-school worker persists a complete immutable
request before reserve, reuses it after admission acknowledgment loss, and links
only its matching task. Local finalization follows known execution/settlement
and current owner facts; its profile/outbox/marker commit once. Used claim
identity blocks schema rollback. Bounded failures retain operator work; unknown
provider outcomes never cause blind provider retries or money compensation.
Automatic expiry emits a system close event and retains the original initiator
only as run correlation. Native tests use explicit foreign owner facts; live
owner/provider acceptance and remaining C4.2 work are separate.
