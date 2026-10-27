<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

interface ActorPrincipal
{
    /** Current canonical account authorized for this school and exact owner operation. */
    public function accountId(?string $credential, ?string $schoolId, string $operation): string;
}
