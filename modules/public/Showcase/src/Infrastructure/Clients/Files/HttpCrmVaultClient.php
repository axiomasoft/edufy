<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Clients\Files;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Showcase\Application\Ports\Files\CrmVaultPort;

final readonly class HttpCrmVaultClient implements CrmVaultPort
{
    /**
     * @param  Closure(): WireClient  $client
     * @param  Closure(string, string): ?string  $credential
     */
    public function __construct(private Closure $client, private TenantContext $tenant, private Closure $credential) {}

    public function ensureLeadFolder(string $schoolId, string $requestId, string $operationId, string $actorId): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('CRM folder provisioning requires no enclosing transaction.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (! Str::isUuid($requestId)) {
            throw new LogicException('CRM enrollment request identifier must be a UUID.');
        }
        $path = '/leads/'.$requestId;
        $reply = ($this->client)()->call('files.crm_vault.ensure_folder', [
            'drive_profile' => 'crm-school-vault',
            'owner_ref' => 'school_crm:'.$schoolId,
            'folder_path' => $path,
            'properties' => [
                'crm_entity_type' => 'enrollment_request',
                'crm_entity_id' => $requestId,
                'school_id' => $schoolId,
            ],
        ], new CallContext($operationId, CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $schoolId, 'purpose' => 'crm_vault.ensure_folder',
        ], actorCredential: ($this->credential)($schoolId, $actorId)));

        $result = $reply->data['result'] ?? [];
        if (! $reply->ok() || $reply->pending() || ! Str::isUuid($result['node_id'] ?? '')
            || ($result['folder_path'] ?? null) !== $path) {
            throw new CapabilityUnavailable('files.crm_vault.ensure_folder', 'files',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }

        return $result['node_id'];
    }
}
