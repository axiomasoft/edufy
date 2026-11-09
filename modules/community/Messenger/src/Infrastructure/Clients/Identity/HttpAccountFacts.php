<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Clients\Identity;

use Messenger\Application\Ports\Identity\AccountFacts;

/** Age in whole years over identity.principal.resolve; no birth date crosses the wire (null = unknown). */
final readonly class HttpAccountFacts implements AccountFacts
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function ageYears(string $userId): ?int
    {
        $years = $this->principals->one($userId, 'account_facts.age_years')['age']['years'];

        return is_int($years) ? $years : null;
    }
}
