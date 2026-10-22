<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use Marketplace\Application\Ports\Identity\AccountReader;

final readonly class HttpAccountReader implements AccountReader
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function exists(string $userId): bool
    {
        return $this->principals->one($userId, 'account_reader.exists')['exists'];
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return $this->principals->one($userId, 'account_reader.is_platform_administrator')['platform_administrator'];
    }
}
