<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use LogicException;

final class PrincipalGuard implements Guard
{
    private ?PrincipalUser $principal = null;

    public function __construct(private readonly PrincipalResolver $resolver) {}

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return ! $this->check();
    }

    public function user(): ?PrincipalUser
    {
        return $this->principal = $this->resolver->resolve();
    }

    public function id(): ?string
    {
        return $this->user()?->getAuthIdentifier();
    }

    /** @param array<string, mixed> $credentials */
    public function validate(array $credentials = []): bool
    {
        throw new LogicException('Credentials may only be validated by the identity owner.');
    }

    public function hasUser(): bool
    {
        return $this->principal !== null;
    }

    public function setUser(Authenticatable $user): static
    {
        throw new LogicException('A principal must come from the verified owner resolver.');
    }
}
