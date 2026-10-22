<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Clients\Identity;

use SchoolOrg\Application\Ports\Identity\AccountGrants;

/** Merge state over identity.principal.resolve (status=merged); an unclear answer fails closed. */
final readonly class HttpAccountGrants implements AccountGrants
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function isMerged(string $userId): bool
    {
        return $this->principals->one($userId, 'account_grants.is_merged')['status'] === 'merged';
    }
}
