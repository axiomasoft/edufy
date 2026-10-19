<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\School;

use Closure;
use Clubs\Application\Ports\School\SchoolParticipants;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

final readonly class HttpSchoolParticipants implements SchoolParticipants
{
    private const string CAPABILITY = 'academy.school.participants.read';

    /** @param Closure(string, string): CallContext $context school id, purpose */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function page(string $schoolId, ?string $cursor): array
    {
        $result = $this->client->call('school.participants.read', ['school_id' => $schoolId, 'cursor' => $cursor], ($this->context)($schoolId, 'participants.read'));
        if (! $result->ok()) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:'.$result->error?->value.':'.$result->outcome->value);
        }
        $row = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        $ids = is_array($row) ? ($row['participant_ids'] ?? null) : null;
        $next = is_array($row) ? ($row['next_cursor'] ?? null) : null;
        if (! is_array($ids) || ($next !== null && ! is_string($next)) || array_filter($ids, fn ($id): bool => ! is_string($id)) !== []) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:contract_violation:unknown');
        }

        return ['ids' => array_values($ids), 'next' => $next];
    }
}
