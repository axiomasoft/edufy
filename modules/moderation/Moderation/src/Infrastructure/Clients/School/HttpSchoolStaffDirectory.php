<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\School\SchoolStaffDirectory;

final readonly class HttpSchoolStaffDirectory implements SchoolStaffDirectory
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function isStaff(string $userId): bool
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school') {
            throw new CapabilityUnavailable('moderation.school.school_staff_directory.isStaff', 'school', 'explicit_school_required');
        }
        if (DB::transactionLevel() !== 0) {
            throw new CapabilityUnavailable('moderation.school.school_staff_directory.isStaff', 'school', 'owner_io_requires_no_transaction');
        }
        $school = $key->storedId();
        $result = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $userId, 'school_id' => $school, 'permissions' => [], 'purpose' => 'school_staff_directory.is_staff',
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => 'actor_context.resolve',
        ]));
        $facts = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($facts)
            || ($facts['actor_id'] ?? null) !== $userId || ! is_string($facts['decision_version'] ?? null) || $facts['decision_version'] === ''
            || ! is_array($facts['memberships'] ?? null) || ! array_is_list($facts['memberships']) || count($facts['memberships']) > 1
            || (isset($facts['memberships'][0]) && ($facts['memberships'][0]['school_id'] ?? null) !== $school)
            || ($facts['roles'] ?? null) !== []) {
            throw new CapabilityUnavailable('moderation.school.school_staff_directory.isStaff', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $facts['memberships'][0]['staff'] ?? false;
    }
}
