<?php

declare(strict_types=1);

namespace App\Runtime\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;

final class PrincipalGuard implements Guard
{
    private ?PrincipalUser $principal = null;

    public function __construct(private readonly PrincipalResolver $resolver) {}
    public function check(): bool { return $this->user() !== null; }
    public function guest(): bool { return ! $this->check(); }
    public function user(): ?PrincipalUser { return $this->principal = $this->resolver->resolve(); }
    public function id(): ?string { return $this->user()?->getAuthIdentifier(); }
    public function validate(array $credentials = []): bool { throw new \LogicException('Credentials may only be validated by Identity.'); }
    public function hasUser(): bool { return $this->principal !== null; }
    public function setUser(Authenticatable $user): static { throw new \LogicException('A Principal must come from the verified owner resolver.'); }
}
