<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Clients\Moderation;

use Closure;
use Contingent\Contracts\SanctionGate;
use Contingent\Contracts\TeachingSanctionReader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/**
 * Teaching sanctions are moderation-owned facts (moderation.sanctions.check).
 * Fast-track vetting and teaching admission ask the owner; an unanswered lookup fails closed.
 */
final readonly class HttpTeachingSanctionLookup implements SanctionGate, TeachingSanctionReader
{
    public const string OPERATION = 'moderation.sanctions.check';

    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function permitsFastTrack(string $userId): bool
    {
        return ! $this->hasBlockingSanction($userId);
    }

    public function hasNoActiveTeachingSanction(string $userId): bool
    {
        return ! $this->hasBlockingSanction($userId);
    }

    private function hasBlockingSanction(string $userId): bool
    {
        $result = $this->client->call(self::OPERATION, ['actor_id' => $userId, 'capability' => 'teaching'], ($this->context)('sanctions.check', null));
        $facts = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_array($facts) || ! is_bool($facts['blocked'] ?? null) || ! is_array($facts['sanction_ids'] ?? null)
            || $facts['blocked'] !== ($facts['sanction_ids'] !== [])) {
            throw new CapabilityUnavailable('school.moderation.sanctions.check', 'moderation',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $facts['blocked'];
    }
}
