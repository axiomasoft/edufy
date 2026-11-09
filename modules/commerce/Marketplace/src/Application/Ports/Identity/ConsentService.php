<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentService (owner: identity); owner protocol integration pending. */
interface ConsentService
{
    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord;
}
