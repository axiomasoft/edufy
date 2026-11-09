# Prepared SchoolOrg census client (P4.6)

`Platform\Contracts\SchoolTenantCensus` and
`Platform\Infrastructure\Clients\Owners\HttpSchoolTenantCensus` consume only
the public `school.tenants.census` Wire operation. The owner protocol is documented
in [SchoolOrg census](../../audits/target-architecture/p46-school-census-20261028/protocol.md).
The port is unbound. No lifecycle directory, acknowledgement, purge or erasure
binding changes; census observations authorize no effects or cutover.

`collect($censusId, $limit = 1000)` uses a caller-retained canonical UUID for the
initial operation. Each continuation uses a fresh transport operation, the same
correlation/census identity and page limit, and the exact opaque next cursor.
The client checks response identity, unchanged generation, strict UUID order,
duplicates, cumulative count and the public chained SHA256 digest, including
`is_active`. Wire validates envelopes, schemas and transport operation continuity.
It buffers at most 100000 tenants across at most 100 enumeration requests.
Exceeding either bound fails without returning a prefix. Larger inventories need
a separately designed resumable consumer; this client never truncates a census.

Before returning, `collect` makes one additional explicit request with the terminal
proof as cursor. The owner must return no rows and the identical terminal
certificate/count/digest. A genuine empty census therefore requires two successful
requests too. Returned data contains the complete ordered tenants, owner fields
and original `limit`; it is a local collection, not a single Wire page.
`revalidate($census)` repeats that explicit owner check later, after checking the
local count, digest and order. There is no cached currentness flag. A successful
validation certifies the generation at that instant only; owner writes can commit
immediately afterwards. It is not an immutable lifecycle batch or execution receipt.

Missing credentials, transport loss, pending/invalid responses, stale generation,
invalid/foreign proofs, denied grants and unavailable owner state throw
`CapabilityUnavailable` for `school.tenants.census`. No rows escape, and the client
does not restart or retry automatically. For an explicit retry after a lost initial
reply, reuse the census UUID. A stale census must be discarded; a caller may start
a new collection at null using a new census UUID. Proofs remain opaque: Platform
neither decodes them nor receives the owner's signing key.

## Explicit bootstrap, disabled by default

No credentials or grants are installed here. Construction without a configured
client uses `new HttpSchoolTenantCensus(null)` and fails closed. Deployment requires
an explicit Platform-to-School bearer of at least 32 bytes, the exact operation
`school.tenants.census` in its School credential allowlist, and
`school.wire.tenant_census_machine_grants.platform = ['school']` on the owner.
Ordinary tenant directory grants and actor credentials provide no census authority.
These are configuration requirements for later activation, not enabled settings.

```php
$wire = new \Edufy\Wire\Client\WireClient(
    new \Edufy\Wire\Contracts\ContractCatalog($contractsDirectory),
    new \Edufy\Wire\Client\OwnerEndpoint(
        'platform', 'school', $schoolHttpsUrl, $platformSchoolCensusSecret,
    ),
);
$census = new \Platform\Infrastructure\Clients\Owners\HttpSchoolTenantCensus($wire);
```

The endpoint must use HTTPS and a non-test secret outside explicit test transports.
Keep this recipe unbound until separate integration and authority work is approved.
School's operation ports declare both prepared methods, and Platform's service
manifest declares the exact consumed operation. No database objects are added.
