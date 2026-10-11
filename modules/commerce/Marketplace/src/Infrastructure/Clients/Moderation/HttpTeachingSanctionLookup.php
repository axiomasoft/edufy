<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Moderation;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Marketplace\Application\Ports\Moderation\TeachingSanctionLookup;

/** C5.1: blocking teaching sanction of an author from the moderation owner (platform scope); an outage is never "no sanction". */
final readonly class HttpTeachingSanctionLookup implements TeachingSanctionLookup
{
    public const string OPERATION = 'moderation.teaching_sanction_lookup.has_blocking_sanction';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function hasBlockingSanction(string $userId): bool
    {
        $result = $this->client->call(self::OPERATION, ['user_id' => $userId], ($this->context)('teaching_sanction_lookup', null));
        $answer = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_bool($answer)) {
            throw new CapabilityUnavailable('commerce.'.self::OPERATION, 'moderation', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $answer;
    }
}
