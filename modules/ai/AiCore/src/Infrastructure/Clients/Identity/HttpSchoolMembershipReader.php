<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\SchoolMembershipData;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

/** AI reads the existing Identity facade; School remains the membership owner. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function schoolIds(string $userId): array
    {
        return $this->read('school_ids', ['user_id' => $userId], null);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $facts = $this->read('in_school', ['user_id' => $userId, 'school_id' => $schoolId], $schoolId);

        return new SchoolMembershipData($facts['student'], $facts['parent'], $facts['positions'], $facts['homeroom_class_ids']);
    }

    private function read(string $operation, array $payload, ?string $school): array
    {
        if (! Str::isUuid($payload['user_id'])) {
            throw new CapabilityUnavailable('ai.identity.school_membership_reader.'.($operation === 'school_ids' ? 'schoolIds' : 'inSchool'), 'identity', 'invalid_subject');
        }
        $result = $this->client->call('identity.school_membership_reader.'.$operation, $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => $school === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $school,
                'purpose' => 'school_membership_reader.'.$operation],
        ));
        if (! $result->ok() || $result->pending() || ! is_array($result->data['result'] ?? null)) {
            $method = $operation === 'school_ids' ? 'schoolIds' : 'inSchool';
            throw new CapabilityUnavailable('ai.identity.school_membership_reader.'.$method, 'identity', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $result->data['result'];
    }
}
