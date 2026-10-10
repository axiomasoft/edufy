<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Contracts\Actor;

/** Actor id is the principal account id. No identity user and no profile fields. */
final readonly class PrincipalActor implements Actor
{
    public function __construct(private string $accountId) {}

    public function getChatomId(): string
    {
        return $this->accountId;
    }

    public function getChatomName(): string
    {
        return $this->accountId;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
