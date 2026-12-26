<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Clients\Files;

use Closure;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort;

final readonly class HttpSchoolCrmVaultClient implements SchoolCrmVaultPort
{
    /**
     * @param  Closure(): WireClient  $client
     * @param  Closure(string, string): ?string  $credential
     * @param  Closure(string, string): bool  $entitlement
     */
    public function __construct(
        private Closure $client,
        private TenantContext $tenant,
        private Closure $credential,
        private Closure $entitlement,
    ) {}

    public function allowsCrm(string $schoolId, string $actorId): bool
    {
        $this->assertScope($schoolId);

        return ($this->entitlement)($schoolId, $actorId);
    }

    public function ensureProcessFolder(string $schoolId, string $processId, string $operationId, string $actorId): string
    {
        if (! Str::isUuid($processId)) {
            throw new LogicException('CRM process identifier must be a UUID.');
        }
        $path = '/processes/'.$processId;
        $result = $this->call('files.crm_vault.ensure_folder', 'crm_vault.ensure_folder', $schoolId, $actorId, $operationId, [
            'drive_profile' => 'crm-school-vault',
            'owner_ref' => 'school_crm:'.$schoolId,
            'folder_path' => $path,
            'properties' => ['crm_entity_type' => 'process_instance', 'crm_entity_id' => $processId, 'school_id' => $schoolId],
        ]);
        if (! Str::isUuid($result['node_id'] ?? '') || ($result['folder_path'] ?? null) !== $path) {
            throw new CapabilityUnavailable('files.crm_vault.ensure_folder', 'files', 'wire:contract_violation:unknown');
        }

        return $result['node_id'];
    }

    public function authorizeAttachment(string $schoolId, string $fileId, string $actorId): ?array
    {
        if (! Str::isUuid($fileId)) {
            return null;
        }

        return $this->call('files.downloads.authorize', 'downloads.authorize', $schoolId, $actorId, CallContext::uuid(), [
            'file_id' => $fileId, 'actor_id' => $actorId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function call(string $operation, string $purpose, string $schoolId, string $actorId, string $operationId, array $payload): ?array
    {
        $this->assertScope($schoolId);
        $reply = ($this->client)()->call($operation, $payload, new CallContext($operationId, CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $schoolId, 'purpose' => $purpose,
        ], actorCredential: ($this->credential)($schoolId, $actorId)));
        if (! $reply->ok() || $reply->pending()) {
            throw new CapabilityUnavailable($operation, 'files',
                'wire:'.($reply->error->value ?? 'contract_violation').':'.$reply->outcome->value);
        }

        return $reply->data['result'] ?? null;
    }

    private function assertScope(string $schoolId): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('CRM workspace owner calls require no enclosing transaction.');
        }
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
    }
}
