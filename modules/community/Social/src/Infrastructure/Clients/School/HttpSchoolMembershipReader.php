<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\School;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Social\Application\Ports\School\SchoolMembershipData;
use Social\Application\Ports\School\SchoolMembershipReader;

/** Fresh school-owned actor facts; no Identity relay or consumer cache. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    /** @param Closure(string, ?string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        $purpose = 'school_membership_reader.in_school';
        $context = ($this->context)($purpose, $schoolId);
        if ($context->scope['type'] !== 'school' || $context->scope['owner'] !== 'school' || $context->scope['id'] !== $schoolId) {
            throw new CapabilityUnavailable('community.school.'.$purpose, 'school', 'school_scope_required');
        }
        $reply = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => $schoolId, 'permissions' => [], 'purpose' => $purpose,
        ], $context);
        $facts = $reply->ok() ? ($reply->data['result'] ?? null) : null;
        if (! is_array($facts) || ($facts['actor_id'] ?? null) !== $userId || count($facts['memberships']) > 1) {
            throw new CapabilityUnavailable('community.school.'.$purpose, 'school', 'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }
        $membership = $facts['memberships'][0] ?? null;
        if ($membership !== null && $membership['school_id'] !== $schoolId) {
            throw new CapabilityUnavailable('community.school.'.$purpose, 'school', 'wire:foreign_school');
        }

        return new SchoolMembershipData(
            student: $membership['student'] ?? false,
            parent: $membership['parent'] ?? false,
            positions: $membership['positions'] ?? [],
            homeroomClassIds: $membership['homeroom_class_ids'] ?? [],
        );
    }
}
