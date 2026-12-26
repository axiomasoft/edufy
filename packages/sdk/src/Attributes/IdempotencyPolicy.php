<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

enum IdempotencyPolicy: string
{
    case NONE = 'none';
    case OPTIONAL = 'optional';
    case REQUIRED_JCS_STRICT = 'required_jcs_strict';
    case REQUIRED_JCS_BODY = 'required_jcs_body';

    public function requiresKey(): bool
    {
        return $this === self::REQUIRED_JCS_STRICT || $this === self::REQUIRED_JCS_BODY;
    }
}
