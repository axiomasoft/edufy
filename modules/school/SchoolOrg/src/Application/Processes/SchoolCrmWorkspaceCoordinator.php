<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Processes;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use SchoolOrg\Application\Ports\Files\SchoolCrmVaultPort;

final readonly class SchoolCrmWorkspaceCoordinator
{
    public function __construct(private SchoolCrmVaultPort $vault, private TenantContext $tenant) {}

    public function provision(string $schoolId, string $processId, string $operationId, string $actorId): string
    {
        $this->assertEntitled($schoolId, $actorId);

        return $this->vault->ensureProcessFolder($schoolId, $processId, $operationId, $actorId);
    }

    /** @return array<string, mixed>|null A file receipt issued by Files for the active K2 binding. */
    public function authorizeAttachment(string $schoolId, string $fileId, string $actorId): ?array
    {
        $this->assertEntitled($schoolId, $actorId);

        return $this->vault->authorizeAttachment($schoolId, $fileId, $actorId);
    }

    private function assertEntitled(string $schoolId, string $actorId): void
    {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (! $this->vault->allowsCrm($schoolId, $actorId)) {
            throw new AuthorizationException('The school CRM entitlement is required.');
        }
    }
}
