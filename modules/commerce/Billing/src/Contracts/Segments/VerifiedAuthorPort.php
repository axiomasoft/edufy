<?php

declare(strict_types=1);

namespace Billing\Contracts\Segments;

interface VerifiedAuthorPort
{
    public function isVerifiedAuthorForUser(string $userId): bool;
}
