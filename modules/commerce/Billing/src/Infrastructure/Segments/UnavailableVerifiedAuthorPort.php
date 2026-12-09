<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Segments;

use Billing\Contracts\Segments\VerifiedAuthorPort;

final class UnavailableVerifiedAuthorPort implements VerifiedAuthorPort
{
    public function isVerifiedAuthorForUser(string $userId): bool
    {
        return false;
    }
}
