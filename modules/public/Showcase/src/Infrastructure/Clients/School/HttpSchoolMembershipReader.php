<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Showcase\Application\Ports\School\SchoolMembershipData;
use Showcase\Application\Ports\School\SchoolMembershipReader;

/** Reads fresh membership facts directly from School in the caller's explicit school tenant. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $purpose = 'school_membership_reader.in_school';
        $reply = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId,
            'school_id' => $schoolId,
            'permissions' => [],
            'purpose' => $purpose,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'school', 'id' => $schoolId, 'purpose' => $purpose,
        ]));
        $facts = $reply->data['result'] ?? null;
        if (! $reply->ok() || $reply->pending() || ! is_array($facts) || ($facts['actor_id'] ?? null) !== $userId
            || ! is_array($facts['memberships'] ?? null) || ! array_is_list($facts['memberships']) || count($facts['memberships']) > 1) {
            throw new CapabilityUnavailable('public.school.school_membership_reader.inSchool', 'school',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }
        $membership = $facts['memberships'][0] ?? null;
        if ($membership !== null && $membership['school_id'] !== $schoolId) {
            throw new CapabilityUnavailable('public.school.school_membership_reader.inSchool', 'school', 'wire:foreign_school');
        }

        return new SchoolMembershipData(
            student: $membership['student'] ?? false,
            parent: $membership['parent'] ?? false,
            positions: $membership['positions'] ?? [],
            homeroomClassIds: $membership['homeroom_class_ids'] ?? [],
        );
    }
}
