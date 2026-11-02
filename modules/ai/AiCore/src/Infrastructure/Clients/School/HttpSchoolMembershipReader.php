<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\School;

use AiCore\Application\Ports\School\SchoolMembershipData;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

/** Membership truth comes directly from School; selector facts never grant scoped authority. */
final readonly class HttpSchoolMembershipReader implements SchoolMembershipReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function schoolIds(string $userId): array
    {
        return array_column($this->read($userId, null), 'school_id');
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $memberships = $this->read($userId, $schoolId);
        if ($memberships === []) {
            return new SchoolMembershipData(false, false, [], []);
        }
        $facts = $memberships[0];

        return new SchoolMembershipData($facts['student'], $facts['parent'], $facts['positions'], $facts['homeroom_class_ids'],
            $facts['staff_verified'], $facts['teaching_class_ids']);
    }

    /** @return list<array{school_id:string,student:bool,parent:bool,positions:list<string>,homeroom_class_ids:list<string>,staff_verified:bool,teaching_class_ids:list<string>}> */
    private function read(string $userId, ?string $school): array
    {
        $method = $school === null ? 'schoolIds' : 'inSchool';
        if (! Str::isUuid($userId)) {
            throw $this->unavailable($method, 'invalid_subject');
        }
        $result = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => $school, 'permissions' => [], 'purpose' => 'school_membership_reader.'.$method,
        ], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => $school === null ? 'platform' : 'school', 'owner' => 'school', 'id' => $school,
                'purpose' => 'school.actor_context.resolve'],
        ));
        $context = is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! $result->ok() || $result->pending() || ! is_array($context) || ($context['actor_id'] ?? null) !== $userId
            || ! is_array($context['memberships'] ?? null) || ! array_is_list($context['memberships'])) {
            throw $this->unavailable($method, $result->error->value ?? 'contract_violation');
        }
        $memberships = [];
        foreach ($context['memberships'] as $row) {
            if (! is_array($row) || ! is_string($row['school_id'] ?? null) || ! Str::isUuid($row['school_id'])
                || ! is_bool($row['student'] ?? null) || ! is_bool($row['parent'] ?? null) || ! is_bool($row['staff_verified'] ?? null)) {
                throw $this->unavailable($method, 'contract_violation');
            }
            $memberships[] = ['school_id' => $row['school_id'], 'student' => $row['student'], 'parent' => $row['parent'],
                'staff_verified' => $row['staff_verified'], 'positions' => $this->strings($row['positions'] ?? null),
                'homeroom_class_ids' => $this->strings($row['homeroom_class_ids'] ?? null),
                'teaching_class_ids' => $this->strings($row['teaching_class_ids'] ?? null)];
        }
        $schoolIds = array_column($memberships, 'school_id');
        if (count(array_unique($schoolIds)) !== count($memberships)
            || ($school !== null && $schoolIds !== [] && $schoolIds !== [$school])) {
            throw $this->unavailable($method, 'contract_violation');
        }

        return $memberships;
    }

    /** @return list<string> */
    private function strings(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->unavailable('read', 'contract_violation');
        }
        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw $this->unavailable('read', 'contract_violation');
            }
        }

        return $value;
    }

    private function unavailable(string $method, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.school.school_membership_reader.'.$method, 'school', 'wire:'.$reason);
    }
}
