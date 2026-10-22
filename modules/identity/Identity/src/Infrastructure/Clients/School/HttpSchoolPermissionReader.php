<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Clients\School;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Identity\Contracts\SchoolPermissionReader;

final readonly class HttpSchoolPermissionReader implements SchoolPermissionReader
{
    public function __construct(private WireClient $client, private TenantContext $tenant) {}

    public function roleFor(string $actorId, string $permission): ?string
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw new CapabilityUnavailable('identity.school_permissions', 'school', 'explicit_school_required');
        }
        $result = $this->client->call('school.actor_context.resolve', [
            'actor_id' => $actorId, 'school_id' => $scope->id, 'permissions' => [$permission], 'purpose' => 'school_permission_reader.role_for',
        ], new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $scope->id, 'purpose' => 'actor_context.resolve'],
        ));
        $facts = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($facts)
            || ($facts['actor_id'] ?? null) !== $actorId || ! is_string($facts['decision_version'] ?? null) || $facts['decision_version'] === ''
            || ! is_array($facts['memberships'] ?? null) || ! array_is_list($facts['memberships']) || count($facts['memberships']) > 1
            || (isset($facts['memberships'][0]) && ($facts['memberships'][0]['school_id'] ?? null) !== $scope->id)
            || ! is_array($facts['roles'] ?? null) || ! array_is_list($facts['roles']) || count($facts['roles']) !== 1
            || ($facts['roles'][0]['permission'] ?? null) !== $permission || ! array_key_exists('role', $facts['roles'][0])
            || ($facts['roles'][0]['role'] !== null && (! is_string($facts['roles'][0]['role']) || $facts['roles'][0]['role'] === ''))) {
            throw new CapabilityUnavailable('identity.school_permissions', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $facts['roles'][0]['role'];
    }
}
