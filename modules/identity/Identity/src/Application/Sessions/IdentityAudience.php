<?php

declare(strict_types=1);

namespace Identity\Application\Sessions;

/** Cookie login belongs only to the identity audience. The cookie name is that audience. */
final class IdentityAudience
{
    public const NAME = 'identity';

    public const COOKIE = 'identity_session';

    public const CREDENTIAL_TTL_SECONDS = 60;

    private function __construct() {}
}
