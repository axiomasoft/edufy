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
 * C1.1: teaching sanctions are moderation-owned facts (moderation.teaching_sanction_lookup.has_blocking_sanction,
 * C5.1). Fast-track vetting and teaching admission ask the owner; an unanswered lookup fails closed.
 */
final readonly class HttpTeachingSanctionLookup implements SanctionGate, TeachingSanctionReader
{
    public const string OPERATION = 'moderation.teaching_sanction_lookup.has_blocking_sanction';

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
        $result = $this->client->call(self::OPERATION, ['user_id' => $userId], ($this->context)('teaching_sanction_lookup.has_blocking_sanction', null));
        $blocking = $result->ok() ? ($result->data['result'] ?? null) : null;
        if (! is_bool($blocking)) {
            throw new CapabilityUnavailable('school.moderation.teaching_sanction_lookup.has_blocking_sanction', 'moderation',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return $blocking;
    }
}
