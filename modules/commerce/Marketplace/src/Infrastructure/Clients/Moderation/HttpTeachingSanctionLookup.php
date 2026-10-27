<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Marketplace\Application\Ports\Moderation\TeachingSanctionLookup;

/** blocking teaching sanction of an author from the moderation owner (platform scope); an outage is never "no sanction". */
final readonly class HttpTeachingSanctionLookup implements TeachingSanctionLookup
{
    public const string OPERATION = 'moderation.sanctions.check';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function hasBlockingSanction(string $userId): bool
    {
        $result = $this->client->call(self::OPERATION, ['actor_id' => $userId, 'capability' => 'teaching'], ($this->context)('sanctions.check', null));
        $answer = $result->ok() ? ($result->data['result']['blocked'] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('commerce.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }
}
