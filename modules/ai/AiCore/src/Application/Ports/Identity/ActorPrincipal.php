<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

interface ActorPrincipal
{
    /** Current canonical account, never an account ID supplied by the caller. */
    public function accountId(?string $credential): string;
}
