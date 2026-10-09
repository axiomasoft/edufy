<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Clients\Government;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use SchoolOrg\Application\Ports\Government\TerritoryReader;
use SchoolOrg\Application\Ports\Government\TerritorySelection;

/**
 * A5.1 pilot consumer adapter: SchoolOrg's own TerritoryReader port over the government owner contract
 * `government.territories.read` (contracts/government/http/v1). Not bound yet — the Unavailable adapter stays bound
 * until the government endpoint exists (C2.1). Every failure fails closed as CapabilityUnavailable with the wire code;
 * the owner's answer is mapped into the consumer's own DTO (no shared PHP types with government).
 */
final readonly class HttpTerritoryReader implements TerritoryReader
{
    public const OPERATION = 'government.territories.read';

    /** @param Closure(): CallContext $context builds the envelope context (fresh operation id per read, current correlation id) */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function activePair(string $countryCode, string $regionCode): ?TerritorySelection
    {
        $result = $this->client->call(self::OPERATION, ['country_code' => $countryCode, 'region_code' => $regionCode], ($this->context)());
        if (! $result->ok()) {
            throw new CapabilityUnavailable('school.government.territory_reader.activePair', 'government',
                'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $pair = $result->data['result'] ?? null;
        if (! is_array($pair)) {
            return null;
        }

        return new TerritorySelection(
            countryId: $pair['country_id'],
            regionId: $pair['region_id'],
            countryCode: $pair['country_code'],
            regionCode: $pair['region_code'],
        );
    }
}
