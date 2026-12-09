<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Files;

interface CrmVaultPort
{
    public function ensureLeadFolder(string $schoolId, string $requestId, string $operationId, string $actorId): string;
}
