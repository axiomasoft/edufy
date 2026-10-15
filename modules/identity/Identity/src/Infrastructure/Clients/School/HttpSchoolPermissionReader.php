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
        return $this->read('role_for', ['actor_id' => $actorId, 'permission' => $permission]);
    }

    public function actorIdsFor(string $permission): array
    {
        return $this->read('actor_ids_for', ['permission' => $permission]);
    }

    private function read(string $operation, array $payload): mixed
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw new CapabilityUnavailable('identity.school_permissions', 'school', 'explicit_school_required');
        }
        $result = $this->client->call('school.school_permission_reader.'.$operation, $payload, new CallContext(
            CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $scope->id, 'purpose' => 'school_permission_reader.'.$operation],
        ));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw new CapabilityUnavailable('identity.school_permissions', 'school', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $result->data['result'];
    }
}
