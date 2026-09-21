<?php

declare(strict_types=1);

namespace Marketplace\Contracts;

interface AuthorStanding
{
    public function isVerified(string $authorProfileId): bool;
}
