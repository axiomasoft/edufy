<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\School;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\School\SchoolMembershipReader;

/** The actor's school list is a platform query, independent of the delivery tenant. No facts are cached. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private WireClient $client) {}

    public function schoolIds(string $userId): array
    {
        $result = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => null, 'permissions' => [], 'purpose' => 'school_membership_reader.school_ids',
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'actor_context.resolve',
        ]));
        $facts = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($facts) || ($facts['actor_id'] ?? null) !== $userId
            || ! is_array($facts['memberships'] ?? null) || ! array_is_list($facts['memberships'])) {
            throw $this->unavailable($result->error->value ?? 'contract_violation');
        }
        $ids = [];
        foreach ($facts['memberships'] as $membership) {
            $id = $membership['school_id'];
            if (in_array($id, $ids, true)) {
                throw $this->unavailable('duplicate_school');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('notifications.school.school_membership_reader.schoolIds', 'school', 'wire:'.$reason);
    }
}
