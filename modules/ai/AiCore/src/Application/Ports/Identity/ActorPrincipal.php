<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

interface ActorPrincipal
{
    /** Current account; delegated credentials must attest this context. Callers retain AI authorization checks. */
    public function accountId(?string $credential, ?string $schoolId, string $operation): string;

    public function accountIdForRun(?string $credential, ?string $schoolId, string $runId, string $operation): string;
}
