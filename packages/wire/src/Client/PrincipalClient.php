<?php

declare(strict_types=1);

namespace Edufy\Wire\Client;

/**
 * Exchange and online validate of an actor credential. Each call hits the owner.
 * A failed call is deny (or unreachable). A successful validation is not stored.
 */
final class PrincipalClient
{
    public function __construct(private readonly WireClient $wire) {}

    public function exchange(string $audience, CallContext $context): PrincipalCall
    {
        return PrincipalCall::from($this->wire->call('identity.principals.exchange', ['audience' => $audience], $context));
    }

    public function validate(string $audience, CallContext $context): PrincipalCall
    {
        return PrincipalCall::from($this->wire->call('identity.principals.validate', ['audience' => $audience], $context));
    }
}
