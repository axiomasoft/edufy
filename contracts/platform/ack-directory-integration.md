# ACK directory integration preparation (P4.6)

`platform.lifecycle_school_directory.read` is an existing Platform query over the
stored current school ACK. The Notifications, Clubs and AiCore adapters are prepared;
their declarations do not install a runtime binding or complete integration.
Notifications retains its unavailable lifecycle binding/admission. Clubs and
configured AiCore retain `HttpLifecycleSchoolDirectory` and the legacy
`school_ids` declaration; unconfigured AiCore retains its unavailable adapter.
Purge, lifecycle activation and legacy retirement require separate work.

## Least privilege owner configuration

Each caller needs its own caller-to-Platform bearer of at least 32 bytes, with
only `platform.lifecycle_school_directory.read` in that credential's operation
allowlist. The authenticated bearer determines the caller; payload and scope do
not select it. Production requires HTTPS and non-test credentials.

The second permission is specific to this ACK operation:

```php
// Deployment configuration recipe only. No credentials or grants ship enabled.
config([
    'platform.wire.credentials' => [
        [
            'caller' => 'notifications',
            'sha256' => hash('sha256', $notificationsPlatformSecret),
            'operations' => ['platform.lifecycle_school_directory.read'],
        ],
        [
            'caller' => 'school',
            'sha256' => hash('sha256', $schoolPlatformSecret),
            'operations' => ['platform.lifecycle_school_directory.read'],
        ],
    ],
    'platform.wire.lifecycle_school_directory_machine_grants' => [
        'notifications' => ['school'],
        'school' => ['school'],
    ],
]);
```

Merge these entries into the deployment's existing credentials rather than
replacing other callers. This operation's grant map defaults to `[]`; grants
are exact caller keys with an array containing the literal `school`. No wildcard
is supported. Missing, foreign or malformed grants fail closed. These entries
grant ACK reads only. Leave `tenant_directory_machine_grants` and all global
grants unchanged: live inventory grants cannot authorize ACK reads, and ACK
grants cannot authorize `platform.tenants.read`, even if a bearer allows both
operations. An existing ACK reader that used an inventory grant must explicitly
configure this new ACK grant before rollout; there is no inventory fallback.

Every call requires `actor_credential: null` and exactly this machine scope:

```json
{"type":"platform","owner":"platform","id":null,"purpose":"lifecycle_school_directory.read"}
```

No school ID belongs in the scope. School is an allowed caller for this local ACK
read; the query never calls School or Government, unlike live tenant inventory.
The operation grants neither user authority nor permission to read school data.

## Prepared client bootstrap

Use the consumer's own row; these variables alone do not activate an adapter.
Notifications has no active ACK client bootstrap in its service provider.
Clubs and AiCore already use their caller-to-Platform endpoint variables for
legacy clients; do not replace those credentials or allowlists during preparation.
Provision or extend actual runtime credentials only during an approved cutover.

| Caller / module | Endpoint | Secret | Prepared adapter |
| --- | --- | --- | --- |
| `notifications` / `Notifications` | `NOTIFICATIONS_PLATFORM_URL` | `NOTIFICATIONS_PLATFORM_CREDENTIAL` | `Notifications\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory` |
| `school` / `Clubs` | `SCHOOL_PLATFORM_URL` | `SCHOOL_PLATFORM_CREDENTIAL` | `Clubs\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory` |
| `ai` / `AiCore` | `AI_PLATFORM_URL` | `AI_PLATFORM_CREDENTIAL` | `AiCore\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory` |

The construction recipe below is deliberately unbound. Choose `$caller` and
`$adapter` from one row, and set `$prefix` to `NOTIFICATIONS_PLATFORM`,
`SCHOOL_PLATFORM` or `AI_PLATFORM`. AiCore will require its own explicit bearer
permission and ACK grant at approved cutover; no AiCore grant is installed here.
`EDUFY_WIRE_CONTRACTS` must point at a directory containing
`_shared/` and `platform/` (normally `/app/contracts` in the image).

```php
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;

$client = new WireClient(
    new ContractCatalog((string) getenv('EDUFY_WIRE_CONTRACTS')),
    new OwnerEndpoint(
        $caller, 'platform',
        (string) getenv($prefix.'_URL'),
        (string) getenv($prefix.'_CREDENTIAL'),
        testing: false,
    ),
);
$directory = new $adapter($client, static fn (string $purpose): CallContext => new CallContext(
    CallContext::uuid(), CallContext::uuid(),
    ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose],
));
```

Tests may explicitly construct an `OwnerEndpoint` with `testing: true` and a
scripted transport. No production fallback URL, secret or implicit grant is
available. Do not bind any prepared adapter to its consumer port here.

## Contracts and failure behavior

The operation and prepared ports are declared in
[`http/v1/operations.json`](http/v1/operations.json); all three consumers add `read`
to `service.json` while retaining `school_ids`. The Platform provides list
already declares both operations and needs no change. The wire shapes remain
[`read.request`](http/v1/lifecycle-school-directory.read.request.schema.json)
and [`read.response`](http/v1/lifecycle-school-directory.read.response.schema.json).

POST `/internal/v1/lifecycle-school-directory/read` with
`{"acknowledgement_id":null,"offset":0,"limit":1000}`. Pin every continuation
to the returned ACK identity and preserve its version and total. The prepared
clients buffer the complete ACK before returning any schools, cap traversal at
100 pages / 100000 schools, and refuse duplicates. The owner preserves stored
order and duplicates; it validates the whole ACK before exposing a page.

Missing/unknown bearer is 401. Missing operation permission, missing ACK grant,
wrong scope or an actor credential is 403. Malformed/unbounded/unpinned payloads
are 422. Missing, empty, malformed, ambiguous, replaced or unavailable ACKs are
503, never a successful empty inventory. Consumers discard the entire traversal
on any failure, including a malformed continuation, changed identity/version/
total or invalid cursor. There is no live inventory or legacy fallback.
