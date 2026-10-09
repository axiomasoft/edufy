<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\Access\Authorizable;
use LogicException;

/** Local framework adapter. A resolver must supply the verified identity. */
final class PrincipalUser implements Authenticatable, AuthorizableContract
{
    use Authorizable;

    public function __construct(private readonly string $id) {}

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
