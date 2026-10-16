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

This is one prerequisite for session closure. Durable session initiator custody,
closure request state and finalization remain subsequent work.
