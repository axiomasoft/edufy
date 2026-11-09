<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Clients\School;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Identity\Application\Ports\School\SchoolMembershipReader;

/** A fresh actor context supplies the school selector, without an Identity membership facade. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private ?WireClient $client) {}

    public function schoolIds(string $userId): array
    {
        if ($this->client === null) {
            throw new CapabilityUnavailable('identity.school_memberships', 'school', 'school_wire_not_configured');
        }
        $purpose = 'school_membership_reader.school_ids';
        // The selector enumerates this actor's schools even when a school tenant is already active.
        $reply = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => null, 'permissions' => [], 'purpose' => $purpose,
        ], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'actor_context.resolve'],
        ));
        $facts = $reply->ok() ? ($reply->data['result'] ?? null) : null;
        if (! is_array($facts) || $facts['actor_id'] !== $userId || $facts['roles'] !== []) {
            throw new CapabilityUnavailable('identity.school_memberships', 'school', 'wire:'.($reply->error->value ?? 'contract_violation'));
        }
        $schools = [];
        foreach ($facts['memberships'] as $membership) {
            $school = $membership['school_id'];
            if (in_array($school, $schools, true)
                || $membership['staff'] !== ($membership['positions'] !== [])
                || ($membership['staff_verified'] && ! $membership['staff'])
                || (! $membership['student'] && ! $membership['parent'] && ! $membership['staff'])) {
                throw new CapabilityUnavailable('identity.school_memberships', 'school', 'wire:contract_violation');
            }
            $schools[] = $school;
        }

        return $schools;
    }
}
