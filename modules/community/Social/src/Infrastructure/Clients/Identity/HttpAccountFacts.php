<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Social\Application\Ports\Identity\AccountFacts;

/** Account existence over identity.principal.resolve; an unclear answer fails closed. */
final readonly class HttpAccountFacts implements AccountFacts
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function exists(string $userId): bool
    {
        return $this->principals->one($userId, 'account_facts.exists')['exists'] === true;
    }
}
