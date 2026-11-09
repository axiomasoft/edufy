<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Moderation\Application\Ports\School\SchoolPermissionReader;

final readonly class HttpSchoolPermissionReader implements SchoolPermissionReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        $school = $this->school();
        $result = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $actorId, 'school_id' => $school, 'permissions' => [$permission], 'purpose' => 'school_permission_reader.role_for',
        ], $this->context($school, 'actor_context.resolve'));
        $facts = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($facts)
            || ($facts['actor_id'] ?? null) !== $actorId || ! is_string($facts['decision_version'] ?? null) || $facts['decision_version'] === ''
            || ! is_array($facts['memberships'] ?? null) || ! array_is_list($facts['memberships']) || count($facts['memberships']) > 1
            || (isset($facts['memberships'][0]) && ($facts['memberships'][0]['school_id'] ?? null) !== $school)
            || ! is_array($facts['roles'] ?? null) || ! array_is_list($facts['roles']) || count($facts['roles']) !== 1
            || ($facts['roles'][0]['permission'] ?? null) !== $permission || ! array_key_exists('role', $facts['roles'][0])
            || ($facts['roles'][0]['role'] !== null && (! is_string($facts['roles'][0]['role']) || $facts['roles'][0]['role'] === ''))) {
            throw new CapabilityUnavailable('moderation.school.school_permission_reader.roleFor', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $facts['roles'][0]['role'];
    }

    public function actorIdsFor(string $permission): array
    {
        $school = $this->school();
        $result = $this->client->call('school.audience.resolve', [
            'school_id' => $school, 'selector' => 'permission_holders', 'permission' => $permission,
        ], $this->context($school, 'audience.resolve'));
        $ids = $result->data['result']['actor_ids'] ?? null;
        if (! $result->ok() || $result->pending() || ($result->data['result']['complete'] ?? null) !== true
            || ! is_array($ids) || ! array_is_list($ids)) {
            throw new CapabilityUnavailable('moderation.school.school_permission_reader.actorIdsFor', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        // WireClient validates every recipient identity against the owner response schema.
        return $ids;
    }

    private function school(): string
    {
        $key = $this->tenant->key();
        if ($key->type !== 'school') {
            throw new CapabilityUnavailable('moderation.school.school_permission_reader.school', 'school', 'explicit_school_required');
        }
        // FSM policies run inside the owning transaction. They must not turn a
        // remote observation into HTTP under that transaction's subject locks.
        if (DB::transactionLevel() !== 0) {
            throw new CapabilityUnavailable('moderation.school.school_permission_reader.school', 'school', 'owner_io_requires_no_transaction');
        }

        return $key->storedId();
    }

    private function context(string $school, string $purpose): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]);
    }
}
