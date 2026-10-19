<?php

declare(strict_types=1);

namespace Files\Tests\Support;

use Files\Application\Permissions\CanonicalActor;

final class FixedActor implements CanonicalActor
{
    public const string SECRET = 'actor-secret';

    public const string ACCOUNT = '01920000-0000-7000-8000-00000000aa01';

    public function accountId(?string $credential): ?string
    {
        return $credential === self::SECRET ? self::ACCOUNT : null;
    }
}
