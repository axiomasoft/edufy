<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;

/** Membership truth stays in School; this adapter preserves Identity's existing public reader. */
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

    public function activeStaffUserIds(): array
    {
        return $this->read('active_staff_user_ids', [], $this->school());
    }

    public function adminDirectorStaffUserIds(): array
    {
        return $this->read('admin_director_staff_user_ids', [], $this->school());
    }

    private function school(): string
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school') {
            throw new CapabilityUnavailable('identity.school_memberships', 'school', 'explicit_school_required');
        }

        return $key->storedId();
    }

    private function read(string $operation, array $payload, ?string $school): array
    {
        $result = $this->client->call('school.school_membership_reader.'.$operation, $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school,
                'purpose' => 'school_membership_reader.'.$operation],
        ));
        if (! $result->ok() || ! is_array($result->data['result'] ?? null)) {
            throw new CapabilityUnavailable('identity.school_memberships', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $result->data['result'];
    }
}
