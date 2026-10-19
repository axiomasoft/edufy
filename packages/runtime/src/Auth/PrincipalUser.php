<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\Access\Authorizable;
use LogicException;

/**
 * Verified principal. It is not an identity user model: ids, scope, audience, expiry and session revision only.
 *
 * @param  array{type: string, owner: string, id: ?string, purpose: string}|null  $scope
 */
final class PrincipalUser implements Authenticatable, AuthorizableContract
{
    use Authorizable;

    /** @param array{type: string, owner: string, id: ?string, purpose: string}|null $scope */
    public function __construct(
        private readonly string $id,
        public readonly string $audience,
        public readonly int $sessionRevision,
        public readonly int $principalRevision,
        public readonly string $expiresAt,
        public readonly ?array $scope = null,
    ) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return '';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void
    {
        throw new LogicException('Sessions belong to the identity owner.');
    }

    public function getRememberTokenName(): string
    {
        return '';
    }
}
