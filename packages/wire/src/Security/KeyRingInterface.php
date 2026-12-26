<?php

declare(strict_types=1);

namespace Edufy\Wire\Security;

interface KeyRingInterface
{
    public function activeKeyId(): string;

    public function secretFor(string $keyId): ?string;
}
